<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Test and Run now (slice 20b): `settings.run`, an extra of the Settings page, given to Admin only. A fresh install gets the
 * same result from the seeder. Other roles can be given it from the roles screen (which also grants them `settings.view`).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore(['code' => 'settings.run', 'name' => 'Run jobs and test connections', 'group' => 'System']);

        $permission = DB::table('permissions')->where('code', 'settings.run')->value('id');
        foreach (DB::table('roles')->where('code', 'admin')->pluck('id') as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permission]);
        }

        Role::forgetCache();
    }

    public function down(): void
    {
        $permission = DB::table('permissions')->where('code', 'settings.run')->value('id');
        if ($permission) {
            DB::table('role_permissions')->where('permission_id', $permission)->delete();
            DB::table('permissions')->where('id', $permission)->delete();
        }

        Role::forgetCache();
    }
};
