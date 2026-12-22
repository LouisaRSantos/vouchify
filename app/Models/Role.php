<?php

namespace App\Models;

use Database\Factories\RoleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

#[Fillable(['code', 'name', 'description', 'is_system', 'is_active', 'is_staff'])]
class Role extends Model
{
    /** @use HasFactory<RoleFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_system' => 'boolean', 'is_active' => 'boolean', 'is_staff' => 'boolean'];
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permissions');
    }

    /**
     * A role's name and permission codes, from the file cache: 0 queries when warm, 1 when cold.
     * Keyed by role id, which the signed-in user row already carries. Permission checks use this, so they cost
     * nothing (docs/optimization.md). Call forgetCache() whenever a role's permissions or name change.
     *
     * @return array{name: string, permissions: list<string>}
     */
    public static function cached(int $roleId): array
    {
        return Cache::rememberForever(self::cacheKey($roleId), function () use ($roleId) {
            $rows = DB::table('roles')
                ->leftJoin('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
                ->leftJoin('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
                ->where('roles.id', $roleId)
                ->get(['roles.name', 'permissions.code']);

            return [
                'name' => (string) ($rows->first()->name ?? ''),
                'permissions' => $rows->pluck('code')->filter()->values()->all(),
            ];
        });
    }

    /** The Admin role's id (the permission rules keep it safe): 0 queries when warm, 1 once when cold. */
    public static function adminId(): ?int
    {
        return Cache::rememberForever('role:admin_id', fn () => DB::table('roles')->where('code', 'admin')->value('id'));
    }

    /** The Customer role's id (customers have no role_id, slice 31a): 0 queries when warm, 1 once when cold. Null if the role is missing. */
    public static function customerId(): ?int
    {
        return Cache::rememberForever('role:customer_id', fn () => DB::table('roles')->where('code', 'customer')->value('id'));
    }

    /** Forget one role's cached permissions, or every role's when no id is given. */
    public static function forgetCache(?int $roleId = null): void
    {
        foreach ($roleId ? [$roleId] : DB::table('roles')->pluck('id') as $id) {
            Cache::forget(self::cacheKey($id));
        }
        if (! $roleId) {
            self::forgetIds(); // a migration or the seeder may have added a role
        }
    }

    /**
     * After a write: forget the role's copy now, and read it again after the response is sent (defer), so the next request finds
     * it warm. The read after the response is outside the query budget (docs/optimization.md, Caches).
     */
    public static function refreshCache(int $roleId): void
    {
        self::forgetCache($roleId);
        defer(fn () => self::cached($roleId));
    }

    /**
     * Fill every role's copy that is missing (CacheWarmer): the role ids come from the cache (1 query the first time), then one query
     * for all the missing roles. 0 queries when everything is warm. Returns how many roles it filled.
     */
    public static function warmCache(): int
    {
        $ids = Cache::get('role:ids') ?? DB::table('roles')->orderBy('id')->pluck('id')->all();
        Cache::forever('role:ids', $ids);
        $missing = array_values(array_filter($ids, fn ($id) => ! Cache::has(self::cacheKey($id))));
        if (! $missing) {
            return 0;
        }

        $rows = DB::table('roles')
            ->leftJoin('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
            ->leftJoin('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->whereIn('roles.id', $missing)
            ->get(['roles.id', 'roles.name', 'permissions.code'])
            ->groupBy('id');
        foreach ($rows as $id => $list) { // the same shape as cached()
            Cache::forever(self::cacheKey((int) $id), [
                'name' => (string) $list->first()->name,
                'permissions' => $list->pluck('code')->filter()->values()->all(),
            ]);
        }

        return $rows->count();
    }

    /** A role was added: the next warm-up reads the role ids again. */
    public static function forgetIds(): void
    {
        Cache::forget('role:ids');
    }

    private static function cacheKey(int $roleId): string
    {
        return "role:{$roleId}";
    }
}
