<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Role;
use App\Support\PermissionRules;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Roles (slice 22a, was the roles card of slice 14b; `roles.view`, `roles.edit`). What each role may do, one box at a time.
 * Slice 22b-1 adds `roles.add` (POST) and the name, description and on/off of a role (PATCH, `roles.edit`). A role is never deleted.
 * Queries: list 2 (auth, roles with what they hold and how many people), one box 3 (auth, one write, log), add 3 (auth, insert, log),
 * change 3 (auth, log row first with INSERT ... SELECT, update; a refused change: auth, the log attempt, one read for the reason).
 */
class RoleController extends Controller
{
    /**
     * GET /api/roles: the page groups (config/roles.php), every role with its grants, and who may edit.
     * One query: the people count is a subselect (a staff role counts its active users, the Customer role counts customers).
     */
    public function index(Request $request): JsonResponse
    {
        $rows = DB::table('roles')
            ->leftJoin('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
            ->leftJoin('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->orderBy('roles.id')
            ->get(['roles.id', 'roles.code', 'roles.name', 'roles.description', 'roles.is_staff', 'roles.is_active', 'roles.is_system', 'permissions.code as perm',
                DB::raw('case when roles.is_staff = 1 then (select count(*) from users where users.role_id = roles.id and users.is_active = 1) else (select count(*) from customers) end as people')]);

        return response()->json([
            'groups' => config('roles.groups'),
            'roles' => $rows->groupBy('id')->map(function ($r) {
                $staff = (bool) $r[0]->is_staff;
                $grants = $r->pluck('perm')->filter()->values();

                return [
                    'id' => $r[0]->id, 'code' => $r[0]->code, 'name' => $r[0]->name, 'description' => $r[0]->description,
                    'staff' => $staff, 'active' => (bool) $r[0]->is_active, 'system' => (bool) $r[0]->is_system, 'people' => (int) $r[0]->people,
                    'grants' => $grants,
                    // `locked`: the boxes the rules keep on for this role (PermissionRules), only while it holds them (a new role starts with nothing,
                    // so its View can be switched on); `allowed`: for the Customer role, the only boxes it can have
                    'locked' => array_values(array_intersect(PermissionRules::locked($r[0]->code === 'admin'), $grants->all())),
                    'allowed' => $staff ? null : PermissionRules::CUSTOMER,
                ];
            })->values(),
            'can' => ['add' => $request->user()->can('roles.add'), 'edit' => $request->user()->can('roles.edit')],
        ]);
    }

    /**
     * PUT /api/roles/{role}/permissions/{code} with {allowed: bool} (3 queries: auth, one write, log).
     * The rules of PermissionRules apply here, in the server: granting an action also grants its page's View, revoking
     * View revokes the whole page, requests.view is never lost, the Admin role keeps users, roles and settings, and the
     * Customer role cannot be given a code outside PermissionRules::CUSTOMER (the write skips it, so `changed` is false).
     * `also` lists the other codes the same call moved (the page flips them too). Asking for the state it is already in
     * changes nothing and writes no log. The role's cached permissions are read again after the response (Role::refreshCache).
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
                $customer = implode(',', array_fill(0, count(PermissionRules::CUSTOMER), '?'));
                // the last condition is the Customer rule: a customer-only code, or a role that is staff
                $changed = DB::affectingStatement(
                    "insert into role_permissions (role_id, permission_id) select ?, id from permissions where code in ({$in})"
                    .' and not exists (select 1 from role_permissions rp where rp.role_id = ? and rp.permission_id = permissions.id)'
                    ." and (code in ({$customer}) or not exists (select 1 from roles where roles.id = ? and roles.is_staff = 0))",
                    [$role, ...$codes, $role, ...PermissionRules::CUSTOMER, $role],
                );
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
            Role::refreshCache($role);
            ActivityLog::record('role.permission_changed', 'user', $request->user()->id, (new Role)->forceFill(['id' => $role]),
                ['permission' => $code, 'before' => ! $allowed, 'after' => $allowed] + ($changed > 1 ? ['rows' => $changed] : []), $request->ip());
        }

        return response()->json(['ok' => true, 'changed' => $changed > 0, 'also' => $also]);
    }

    /**
     * PUT /api/roles/{role}/permissions (slice 22c, Select all; `roles.edit`): many boxes at once, `codes` all turned `allowed` or all off.
     * The same rules as one box (PermissionRules), except that a locked code is skipped, not refused, so one locked box does not fail the
     * click: a grant adds each page's View, a View in a revoke takes its page with it, the Customer role only takes its four codes.
     * 3 queries (auth, one write statement, one log row with the codes and the row count); nothing changed writes no log row (2).
     * `codes` in the answer is what is now on (or off), so the screen needs no reload.
     */
    public function setPermissions(Request $request, int $role): JsonResponse
    {
        $data = $request->validate(
            ['allowed' => 'required|boolean', 'codes' => 'required|array|min:1|max:100', 'codes.*' => 'required|string|distinct'],
            ['allowed.required' => 'Say whether it is allowed.', 'codes.required' => 'Pick at least one permission.', 'codes.min' => 'Pick at least one permission.', 'codes.max' => 'That is too many permissions at once.'],
        );
        $allowed = (bool) $data['allowed'];

        $known = array_keys(RoleAndPermissionSeeder::PERMISSIONS);
        if (array_diff($data['codes'], $known)) {
            return $this->refuse('Unknown permission.');
        }

        // what a role keeps: the Admin's list only matters when a code of it is in play (then the admin id is looked up, cached for good)
        $keep = fn (array $c) => array_values(array_diff($c, PermissionRules::locked(array_intersect($c, PermissionRules::LOCKED_ADMIN) && $role === Role::adminId())));
        if ($allowed) {
            $codes = array_values(array_unique(array_merge(...array_map([PermissionRules::class, 'toGrant'], $data['codes']))));
        } else {
            $codes = $keep($data['codes']);
            $pages = array_map([PermissionRules::class, 'page'], array_filter($codes, [PermissionRules::class, 'revokesPage']));
            $codes = $keep(array_unique([...$codes, ...array_filter($known, fn ($c) => in_array(PermissionRules::page($c), $pages, true))]));
        }
        if (! $codes) {
            return response()->json(['ok' => true, 'changed' => 0, 'codes' => []]);
        }

        $in = implode(',', array_fill(0, count($codes), '?'));
        try {
            if ($allowed) {
                $customer = implode(',', array_fill(0, count(PermissionRules::CUSTOMER), '?'));
                $changed = DB::affectingStatement(
                    "insert into role_permissions (role_id, permission_id) select ?, id from permissions where code in ({$in})"
                    .' and not exists (select 1 from role_permissions rp where rp.role_id = ? and rp.permission_id = permissions.id)'
                    ." and (code in ({$customer}) or not exists (select 1 from roles where roles.id = ? and roles.is_staff = 0))",
                    [$role, ...$codes, $role, ...PermissionRules::CUSTOMER, $role],
                );
            } else {
                $changed = DB::affectingStatement(
                    "delete from role_permissions where role_id = ? and permission_id in (select id from permissions where code in ({$in}))",
                    [$role, ...$codes],
                );
            }
        } catch (QueryException $e) {
            if (str_contains(strtolower($e->getMessage()), 'foreign key')) {
                return response()->json(['message' => 'That role was not found.'], 404);
            }
            throw $e;
        }

        if ($changed) {
            Role::refreshCache($role);
            ActivityLog::record('role.permission_changed', 'user', $request->user()->id, (new Role)->forceFill(['id' => $role]),
                ['permission' => $codes, 'before' => ! $allowed, 'after' => $allowed, 'rows' => $changed], $request->ip());
        }

        return response()->json(['ok' => true, 'changed' => $changed, 'codes' => $codes]);
    }

    /**
     * POST /api/roles (`roles.add`; 3 queries: auth, insert, log): a name and a description. The code is made from the name and never
     * changes. The role is staff, on, not built in, and holds nothing: its permissions are set on the Roles screen. A name that is
     * already taken (the unique name and code indexes decide, no check first) is refused.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true), $this->messages());
        $name = $this->tidy($data['name']);
        $description = $this->tidy($data['description'] ?? '') ?: null;

        try {
            $role = Role::create(['code' => Str::limit(Str::slug($name, '_'), 40, ''), 'name' => $name, 'description' => $description, 'is_system' => false, 'is_active' => true, 'is_staff' => true]);
        } catch (UniqueConstraintViolationException) {
            return $this->refuse(self::TAKEN, 'name');
        }

        Role::forgetIds(); // the warm-up reads the role ids again
        ActivityLog::record('role.created', 'user', $request->user()->id, $role, ['after' => ['name' => $name, 'description' => $description, 'code' => $role->code]], $request->ip());

        return response()->json(['item' => [
            'id' => $role->id, 'code' => $role->code, 'name' => $name, 'description' => $description, 'staff' => true, 'active' => true, 'system' => false,
            'people' => 0, 'grants' => [], 'locked' => [], 'allowed' => null,
        ]], 201);
    }

    /**
     * PATCH /api/roles/{id} (`roles.edit`): name, description and is_active, any of them (the code never changes). 3 queries.
     * The log row is written first with INSERT ... SELECT, so "before" is read in the same query; turning a role off adds the rule to that
     * select and to nothing else: a built-in role stays on, and so does a role an active person still has. When the select finds nothing,
     * nothing is logged and nothing is changed; one read then says why (3 queries). A taken name rolls the log row back.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate($this->rules(false), $this->messages());

        $set = [];
        if (array_key_exists('name', $data)) {
            $set['name'] = $this->tidy($data['name']);
        }
        if (array_key_exists('description', $data)) {
            $set['description'] = $this->tidy($data['description'] ?? '') ?: null;
        }
        if (array_key_exists('is_active', $data)) {
            $set['is_active'] = (int) $data['is_active'];
        }
        if (! $set) {
            return $this->refuse('Nothing to change.');
        }

        $off = isset($set['is_active']) && $set['is_active'] === 0
            ? ' and is_system = 0 and not exists (select 1 from users where users.role_id = roles.id and users.is_active = 1)'
            : '';
        $after = collect(['name', 'description', 'is_active'])->map(fn ($f) => "'{$f}', ".(array_key_exists($f, $set) ? '?' : $f))->implode(', ');
        $meta = "json_object('before', json_object('name', name, 'description', description, 'is_active', is_active), 'after', json_object({$after}))";

        try {
            $found = DB::transaction(function () use ($id, $set, $meta, $off, $request) {
                $logged = DB::affectingStatement(
                    "insert into activity_logs (actor_type, actor_id, action, subject_type, subject_id, meta, ip, created_at) select 'user', ?, 'role.updated', 'role', id, {$meta}, ?, ? from roles where id = ?{$off}",
                    [$request->user()->id, ...array_values($set), $request->ip(), now(), $id],
                );
                if ($logged) {
                    DB::table('roles')->where('id', $id)->update($set); // MySQL counts an unchanged row as 0, so the log row is the proof the role was found
                }

                return (bool) $logged;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->refuse(self::TAKEN, 'name');
        }

        if (! $found) {
            return $this->whyNot($id);
        }

        Role::refreshCache($id); // the cached copy holds the name

        return response()->json(['ok' => true]);
    }

    /** One read to name the reason a change found nothing: no such role, a built-in role, or people who still have it. */
    private function whyNot(int $id): JsonResponse
    {
        $role = DB::table('roles')->where('id', $id)->first(['is_system', DB::raw('(select count(*) from users where users.role_id = roles.id and users.is_active = 1) as people')]);

        if (! $role) {
            return response()->json(['message' => 'That role was not found.'], 404);
        }
        if ($role->is_system) {
            return $this->refuse('A built-in role stays on.', 'is_active');
        }

        return $this->refuse($role->people.' '.($role->people == 1 ? 'person still has' : 'people still have').' this role. Move them to another role first.', 'is_active');
    }

    private const TAKEN = 'A role with that name already exists.';

    /** @return array<string, mixed> */
    private function rules(bool $new): array
    {
        $some = $new ? 'required' : 'sometimes|required';

        return [
            'name' => [...explode('|', $some), 'string', 'max:60', 'regex:/[\pL\pN]/u'], // a letter or a digit, so the code is never empty
            'description' => ($new ? 'nullable' : 'sometimes|nullable').'|string|max:200',
            ...($new ? [] : ['is_active' => 'sometimes|required|boolean']),
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'name.required' => 'Enter a name.', 'name.max' => 'The name can have at most 60 characters.', 'name.regex' => 'The name needs a letter or a number.',
            'description.max' => 'The description can have at most 200 characters.',
        ];
    }

    /** Trim and collapse the spaces inside. */
    private function tidy(?string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $text));
    }

    private function refuse(string $message, ?string $field = null): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => $field ? [$field => [$message]] : []], 422);
    }
}
