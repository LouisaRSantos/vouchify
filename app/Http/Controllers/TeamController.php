<?php

namespace App\Http\Controllers;

use App\Http\Middleware\QueryBudget;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Users (slice 21, was the people half of People and roles, slice 14a; `users.view`, `users.add`, `users.edit`, and `roles.view`, `roles.edit` for the switches). Staff only: customers are not users. No delete: a person is turned off.
 * Queries: list 3 (auth, people joined to their role, roles), add 3 (auth, insert, log), change 3 (auth, log, update).
 * The change writes its log row first with INSERT ... SELECT, so "before" is read in the same query (a read first
 * would be a 4th). Both run in one transaction: a refused update takes the log row back.
 * A new password is hashed (bcrypt, about 300 ms), so those two requests may take 600 ms like sign-in
 * (user's OK, 2026-12-21, docs/optimization.md).
 */
class TeamController extends Controller
{
    private const SLOW_MS = 600;

    private const MIN_PASSWORD = 8;

    /** GET /api/users (slice 21): everyone, the roles with their code (icon, chip), and what this person may change. */
    public function index(Request $request): JsonResponse
    {
        $people = DB::table('users')
            ->join('roles', 'roles.id', '=', 'users.role_id')
            ->orderBy('users.name')
            ->limit(500) // staff is a short list: the screen searches it in the browser
            ->get(['users.id', 'users.name', 'users.email', 'users.role_id', 'users.is_active', 'users.last_login_at', 'users.invite_expires_at',
                DB::raw('(users.password is null) as no_password'), DB::raw('(users.invite_requested_at is not null) as invite_queued')]); // never the hash or the token

        return response()->json([
            'items' => $people->map(fn ($u) => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role_id' => $u->role_id,
                'is_active' => (bool) $u->is_active, 'last_login_at' => $u->last_login_at,
                // invited: no password yet and never signed in (Google sign-in also counts as signed in); queued: the link is waiting to be mailed
                'invited' => (bool) $u->no_password && $u->last_login_at === null, 'invite_queued' => (bool) $u->invite_queued, 'invite_expires_at' => $u->invite_expires_at,
            ])->values(),
            // staff roles only: the Customer role belongs to customers, who are not users (slice 22a)
            'roles' => DB::table('roles')->where('is_staff', true)->orderBy('id')->get(['id', 'code', 'name', 'description', 'is_active as active']),
            'me' => $request->user()->id,
            // cached permissions: no query
            'can' => ['add' => $request->user()->can('users.add'), 'edit' => $request->user()->can('users.edit')],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        // an invite has no password to hash, so it stays fast; a typed password is hashed (600 ms exception)
        $invite = $request->boolean('invite');
        if (! $invite) {
            $request->attributes->set(QueryBudget::SLOW_MS_ATTRIBUTE, self::SLOW_MS);
        }

        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:190',
            'role_id' => 'required|integer',
            'invite' => 'sometimes|boolean',
            'password' => ($invite ? 'nullable' : 'required').'|string|min:'.self::MIN_PASSWORD.'|max:255',
        ], $this->messages());

        $email = mb_strtolower(trim($data['email']));

        // one insert that also checks the role: only a staff role that is on is taken (the Customer role is not a user role, slice 22a; a role turned off cannot be given, slice 22b), so no extra query.
        // The unique email index decides a clash.
        try {
            $made = DB::affectingStatement(
                'insert into users (name, email, password, role_id, is_active, invite_requested_at, created_at, updated_at) select ?, ?, ?, id, 1, ?, ?, ? from roles where id = ? and is_staff = 1 and is_active = 1',
                [trim($data['name']), $email, $invite ? null : Hash::make($data['password']), $invite ? now() : null, now(), now(), $data['role_id']],
            );
        } catch (UniqueConstraintViolationException) {
            return $this->refuse('That email already has an account.', 'email');
        }
        if (! $made) {
            return $this->refuse('Pick a role.', 'role_id');
        }

        $user = (new User)->forceFill(['id' => (int) DB::getPdo()->lastInsertId()]);

        ActivityLog::record('user.created', 'user', $request->user()->id, $user, ['after' => ['name' => trim($data['name']), 'email' => $email, 'role_id' => (int) $data['role_id']]] + ($invite ? ['invite' => true] : []), $request->ip());

        return response()->json(['item' => $this->row($user->id, trim($data['name']), $email, (int) $data['role_id'], $invite)], 201);
    }

    /**
     * name, role_id, is_active, a new password and `invite: true` (mail a set-password link, slice 21b): send any of them.
     * An invite replaces the old link at once and leaves the old password working until a new one is set.
     * You cannot switch yourself off or change your own role.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:120',
            'role_id' => 'sometimes|required|integer',
            'is_active' => 'sometimes|required|boolean',
            'password' => 'sometimes|required|string|min:'.self::MIN_PASSWORD.'|max:255',
            'invite' => 'sometimes|boolean',
        ], $this->messages());
        $invite = $request->boolean('invite');

        $me = $request->user();
        if ($id === $me->id && (isset($data['role_id']) || (isset($data['is_active']) && ! $data['is_active']))) {
            return $this->refuse('You cannot switch yourself off or change your own role. Ask another admin.');
        }
        if (isset($data['password'])) {
            $request->attributes->set(QueryBudget::SLOW_MS_ATTRIBUTE, self::SLOW_MS);
        }

        $set = [];
        foreach (['name', 'role_id', 'is_active'] as $field) {
            if (array_key_exists($field, $data)) {
                $set[$field] = $field === 'name' ? trim($data[$field]) : (int) $data[$field];
            }
        }
        if (! $set && ! isset($data['password']) && ! $invite) {
            return $this->refuse('Nothing to change.');
        }

        // "after" holds the sent value, or the column itself when it was not sent; a password is only logged as changed
        $after = collect(['name', 'role_id', 'is_active'])->map(fn ($f) => "'{$f}', ".(array_key_exists($f, $set) ? '?' : $f))->implode(', ');
        $meta = "json_object('before', json_object('name', name, 'role_id', role_id, 'is_active', is_active), 'after', json_object({$after}), 'password_changed', ?, 'invite_requested', ?)";

        try {
            $changed = DB::transaction(function () use ($id, $set, $data, $meta, $me, $request, $invite) {
                // a new role must be a staff role that is on (the Customer role is not a user role, slice 22a; slice 22b): the same select checks it, so no extra query.
                // Nothing logged means nothing to update: the person, or the role, was not found.
                $roleOk = isset($set['role_id']) ? ' and exists (select 1 from roles where id = ? and is_staff = 1 and is_active = 1)' : '';
                $logged = DB::affectingStatement(
                    "insert into activity_logs (actor_type, actor_id, action, subject_type, subject_id, meta, ip, created_at) select 'user', ?, 'user.updated', 'user', id, {$meta}, ?, ? from users where id = ?{$roleOk}",
                    [$me->id, ...array_values($set), isset($data['password']) ? 1 : 0, $invite ? 1 : 0, $request->ip(), now(), $id, ...(isset($set['role_id']) ? [$set['role_id']] : [])],
                );
                if (! $logged) {
                    return 0;
                }

                $update = $set + (isset($data['password']) ? ['password' => Hash::make($data['password']), 'remember_token' => null] : [])
                    + ($invite ? ['invite_requested_at' => now(), 'invite_token_hash' => null, 'invite_expires_at' => null, 'invite_attempts' => 0] : []);

                return DB::table('users')->where('id', $id)->update($update + ['updated_at' => now()]);
            });
        } catch (QueryException $e) {
            return $this->roleOrThrow($e);
        }

        if (! $changed) {
            return isset($set['role_id'])
                ? $this->refuse('Pick a role.', 'role_id')
                : response()->json(['message' => 'That person was not found.'], 404);
        }

        return response()->json(['ok' => true]);
    }

    /** A role id that does not exist trips the foreign key; anything else is a real error. */
    private function roleOrThrow(QueryException $e): JsonResponse
    {
        if (! str_contains(strtolower($e->getMessage()), 'foreign key')) {
            throw $e;
        }

        return $this->refuse('Pick a role.', 'role_id');
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'name.required' => 'Enter a name.', 'email.required' => 'Enter an email.', 'email.email' => 'Enter a valid email.',
            'role_id.required' => 'Pick a role.', 'password.required' => 'Enter a password.',
            'password.min' => 'The password needs at least '.self::MIN_PASSWORD.' characters.',
        ];
    }

    private function refuse(string $message, ?string $field = null): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => $field ? [$field => [$message]] : []], 422);
    }

    /** @return array<string, mixed> */
    private function row(int $id, string $name, string $email, int $roleId, bool $invite): array
    {
        return ['id' => $id, 'name' => $name, 'email' => $email, 'role_id' => $roleId, 'is_active' => true, 'last_login_at' => null,
            'invited' => $invite, 'invite_queued' => $invite, 'invite_expires_at' => null];
    }
}
