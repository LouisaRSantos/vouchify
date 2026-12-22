<?php

namespace App\Http\Controllers;

use App\Http\Middleware\QueryBudget;
use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\User;
use App\Support\PermissionRules;
use Database\Seeders\RoleAndPermissionSeeder;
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
            'roles' => DB::table('roles')->orderBy('id')->get(['id', 'code', 'name']),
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

        // no check first: the unique email index and the role foreign key decide
        try {
            $user = (new User)->forceFill([
                'name' => trim($data['name']), 'email' => $email, 'role_id' => $data['role_id'],
                'is_active' => true,
            ] + ($invite
                ? ['invite_requested_at' => now()] // no password: the SendInvites job mails the link
                : ['password' => $data['password']])); // the model hashes it
            $user->save();
        } catch (UniqueConstraintViolationException) {
            return $this->refuse('That email already has an account.', 'email');
        } catch (QueryException $e) {
            return $this->roleOrThrow($e);
        }

        ActivityLog::record('user.created', 'user', $request->user()->id, $user, ['after' => ['name' => $user->name, 'email' => $email, 'role_id' => (int) $data['role_id']]] + ($invite ? ['invite' => true] : []), $request->ip());

        return response()->json(['item' => $this->row($user)], 201);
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
                DB::insert(
                    "insert into activity_logs (actor_type, actor_id, action, subject_type, subject_id, meta, ip, created_at) select 'user', ?, 'user.updated', 'user', id, {$meta}, ?, ? from users where id = ?",
                    [$me->id, ...array_values($set), isset($data['password']) ? 1 : 0, $invite ? 1 : 0, $request->ip(), now(), $id],
                );

                $update = $set + (isset($data['password']) ? ['password' => Hash::make($data['password'])] : [])
                    + ($invite ? ['invite_requested_at' => now(), 'invite_token_hash' => null, 'invite_expires_at' => null, 'invite_attempts' => 0] : []);

                return DB::table('users')->where('id', $id)->update($update + ['updated_at' => now()]);
            });
        } catch (QueryException $e) {
            return $this->roleOrThrow($e);
        }

        if (! $changed) {
            return response()->json(['message' => 'That person was not found.'], 404);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * GET /api/team/roles (3 queries: auth, permissions, roles with what they hold): the matrix of slice 14b.
     */
    public function roles(Request $request): JsonResponse
    {
        // the seeder's order (Work, Reference data, System), not the order they were created in
        $order = array_flip(array_keys(RoleAndPermissionSeeder::PERMISSIONS));
        $permissions = DB::table('permissions')->get(['code', 'name', 'group'])->sortBy(fn ($p) => $order[$p->code] ?? 99)->values();
        $rows = DB::table('roles')
            ->leftJoin('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
            ->leftJoin('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->orderBy('roles.id')
            ->get(['roles.id', 'roles.name', 'roles.code as role', 'permissions.code']);

        return response()->json([
            'permissions' => $permissions,
            // `locked`: the switches the rules keep on for this role (PermissionRules)
            'roles' => $rows->groupBy('id')->map(fn ($r) => [
                'id' => $r[0]->id, 'name' => $r[0]->name, 'grants' => $r->pluck('code')->filter()->values(),
                'locked' => PermissionRules::locked($r[0]->role === 'admin'),
            ])->values(),
        ]);
    }

    /**
     * PUT /api/team/roles/{role}/permissions/{code} with {allowed: bool} (3 queries: auth, one write, log).
     * The rules of PermissionRules apply here, in the server: granting an action also grants its page's View, revoking
     * View revokes the whole page, requests.view is never lost and the Admin role keeps users, roles and settings.
     * `also` lists the other codes the same call moved (the page flips them too). Asking for the state it is already in
     * changes nothing and writes no log. The role's cached permissions are cleared.
     */
    public function setPermission(Request $request, int $role, string $code): JsonResponse
    {
        $allowed = $request->validate(['allowed' => 'required|boolean'], ['allowed.required' => 'Say whether it is allowed.'])['allowed'];

        $known = RoleAndPermissionSeeder::PERMISSIONS;
        if (! array_key_exists($code, $known)) {
            return $this->refuse('Unknown permission.');
        }
        if (! $allowed && in_array($code, PermissionRules::LOCKED, true)) {
            return $this->refuse('Everyone keeps seeing their own requests.');
        }
        if (! $allowed && in_array($code, PermissionRules::LOCKED_ADMIN, true) && $role === Role::adminId()) {
            return $this->refuse('The Admin role keeps this one, so the system always has an admin.');
        }

        $page = PermissionRules::page($code);
        $pageWide = ! $allowed && PermissionRules::revokesPage($code);
        $also = $allowed
            ? array_values(array_diff(PermissionRules::toGrant($code), [$code]))
            : ($pageWide ? array_values(array_filter(array_keys($known), fn ($c) => str_starts_with($c, $page.'.') && $c !== $code)) : []);

        try {
            if ($allowed) {
                $codes = PermissionRules::toGrant($code);
                $in = implode(',', array_fill(0, count($codes), '?'));
                $changed = DB::affectingStatement("insert into role_permissions (role_id, permission_id) select ?, id from permissions where code in ({$in}) and not exists (select 1 from role_permissions rp where rp.role_id = ? and rp.permission_id = permissions.id)", [$role, ...$codes, $role]);
            } else {
                $changed = DB::affectingStatement(
                    'delete from role_permissions where role_id = ? and permission_id in (select id from permissions where code '.($pageWide ? 'like ?' : '= ?').')',
                    [$role, $pageWide ? $page.'.%' : $code],
                );
            }
        } catch (QueryException $e) {
            if (str_contains(strtolower($e->getMessage()), 'foreign key')) {
                return response()->json(['message' => 'That role was not found.'], 404);
            }
            throw $e;
        }

        if ($changed) {
            Role::forgetCache($role);
            ActivityLog::record('role.permission_changed', 'user', $request->user()->id, (new Role)->forceFill(['id' => $role]),
                ['permission' => $code, 'before' => ! $allowed, 'after' => $allowed] + ($changed > 1 ? ['rows' => $changed] : []), $request->ip());
        }

        return response()->json(['ok' => true, 'changed' => $changed > 0, 'also' => $also]);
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
    private function row(User $u): array
    {
        return ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role_id' => (int) $u->role_id, 'is_active' => (bool) $u->is_active, 'last_login_at' => null,
            'invited' => $u->password === null, 'invite_queued' => $u->invite_requested_at !== null, 'invite_expires_at' => null];
    }
}
