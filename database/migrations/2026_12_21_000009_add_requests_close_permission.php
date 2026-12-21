<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reject and reopen requests (slice 6d): a new permission, given to Admin only. A fresh install gets the same
 * result from the seeder. Other roles can be given it from the roles screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore(['code' => 'requests.close', 'name' => 'Reject and reopen requests', 'group' => 'Work']);

        $permission = DB::table('permissions')->where('code', 'requests.close')->value('id');
        if ($adminId = DB::table('roles')->where('code', 'admin')->value('id')) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $adminId, 'permission_id' => $permission]);
        }

        Role::forgetCache();
    }

    public function down(): void
    {
        $permission = DB::table('permissions')->where('code', 'requests.close')->value('id');
        if ($permission) {
            DB::table('role_permissions')->where('permission_id', $permission)->delete();
            DB::table('permissions')->where('id', $permission)->delete();
        }

        Role::forgetCache();
    }
};
