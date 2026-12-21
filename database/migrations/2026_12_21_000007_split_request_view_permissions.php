<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One-time access change for an install that already has roles (a fresh install gets the same result from the
 * seeder): Logistics sees every request, and the Account Specialist sees only the requests assigned to them.
 * Touches only those two roles and only these two permissions.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roles = DB::table('roles')->whereIn('code', ['account_specialist', 'logistics'])->pluck('id', 'code');
        if ($roles->isEmpty()) {
            return; // fresh install: the seeder sets this up
        }

        DB::table('permissions')->insertOrIgnore(['code' => 'requests.view_own', 'name' => 'View requests assigned to them', 'group' => 'Work']);
        $all = DB::table('permissions')->where('code', 'requests.view_all')->value('id');
        $own = DB::table('permissions')->where('code', 'requests.view_own')->value('id');

        if (isset($roles['account_specialist'])) {
            DB::table('role_permissions')->where(['role_id' => $roles['account_specialist'], 'permission_id' => $all])->delete();
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roles['account_specialist'], 'permission_id' => $own]);
        }
        if (isset($roles['logistics']) && $all) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roles['logistics'], 'permission_id' => $all]);
        }

        // admin already holds every permission, including the new one
        if ($adminId = DB::table('roles')->where('code', 'admin')->value('id')) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $adminId, 'permission_id' => $own]);
        }

        Role::forgetCache();
    }

    public function down(): void
    {
        $roles = DB::table('roles')->whereIn('code', ['account_specialist', 'logistics'])->pluck('id', 'code');
        $all = DB::table('permissions')->where('code', 'requests.view_all')->value('id');
        $own = DB::table('permissions')->where('code', 'requests.view_own')->value('id');

        if (isset($roles['account_specialist']) && $all) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roles['account_specialist'], 'permission_id' => $all]);
        }
        if (isset($roles['logistics']) && $all) {
            DB::table('role_permissions')->where(['role_id' => $roles['logistics'], 'permission_id' => $all])->delete();
        }
        if ($own) {
            DB::table('role_permissions')->where('permission_id', $own)->delete();
            DB::table('permissions')->where('id', $own)->delete();
        }

        Role::forgetCache();
    }
};
