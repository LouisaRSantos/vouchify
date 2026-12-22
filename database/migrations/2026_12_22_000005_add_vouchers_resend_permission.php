<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Resend voucher emails (slice 18b): a new permission, given to Admin and the Account Specialist. A fresh install gets the
 * same result from the seeder. Other roles can be given it from the roles screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore(['code' => 'vouchers.resend', 'name' => 'Resend voucher emails', 'group' => 'Work']);

        $permission = DB::table('permissions')->where('code', 'vouchers.resend')->value('id');
        foreach (DB::table('roles')->whereIn('code', ['admin', 'account_specialist'])->pluck('id') as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permission]);
        }

        Role::forgetCache();
    }

    public function down(): void
    {
        $permission = DB::table('permissions')->where('code', 'vouchers.resend')->value('id');
        if ($permission) {
            DB::table('role_permissions')->where('permission_id', $permission)->delete();
            DB::table('permissions')->where('id', $permission)->delete();
        }

        Role::forgetCache();
    }
};
