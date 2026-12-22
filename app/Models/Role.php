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

    /** Forget one role's cached permissions, or every role's when no id is given. */
    public static function forgetCache(?int $roleId = null): void
    {
        foreach ($roleId ? [$roleId] : DB::table('roles')->pluck('id') as $id) {
            Cache::forget(self::cacheKey($id));
        }
    }

    private static function cacheKey(int $roleId): string
    {
        return "role:{$roleId}";
    }
}
