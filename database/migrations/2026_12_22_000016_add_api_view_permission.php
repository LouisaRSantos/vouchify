<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The API logs screen (slice 24b): `api.view`, the only code of the page until Retry (24c), given to Admin only. A fresh install
 * gets the same result from the seeder. Other roles can be given it from the roles screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore(['code' => 'api.view', 'name' => 'View API logs', 'group' => 'System']);

        $permission = DB::table('permissions')->where('code', 'api.view')->value('id');
        foreach (DB::table('roles')->where('code', 'admin')->pluck('id') as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permission]);
        }

        Role::forgetCache();
    }

    public function down(): void
    {
        $permission = DB::table('permissions')->where('code', 'api.view')->value('id');
        if ($permission) {
            DB::table('role_permissions')->where('permission_id', $permission)->delete();
            DB::table('permissions')->where('id', $permission)->delete();
        }

        Role::forgetCache();
    }
};
