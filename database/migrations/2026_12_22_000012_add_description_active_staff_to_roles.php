<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Roles screen (slice 22a): a description, an on/off flag and a staff flag on `roles`, and the Customer role. Customers are not
 * users (own table, own sign-in in slice 30), so the Customer role has `is_staff = 0` and no `users` row ever holds it.
 * A fresh install gets the same result from the seeder; the role is only added here when the install already has roles.
 */
return new class extends Migration
{
    private const DESCRIPTIONS = [
        'admin' => 'Runs the system: settings, users, roles and reference data.',
        'account_specialist' => 'Checks each claim and its proof, then endorses it or sends it back.',
        'logistics' => 'Checks the DR against the ERP and approves the voucher amount.',
        'customer' => 'Files claims and sees only their own orders and vouchers.',
    ];

    private const CUSTOMER = ['requests.view', 'requests.add', 'requests.edit', 'vouchers.view'];

    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->string('description', 200)->nullable()->after('name');
            $table->boolean('is_active')->default(true)->after('is_system');
            $table->boolean('is_staff')->default(true)->after('is_active');
        });

        if (DB::table('roles')->exists()) {
            foreach (self::DESCRIPTIONS as $code => $text) {
                DB::table('roles')->where('code', $code)->update(['description' => $text]);
            }

            DB::table('roles')->insertOrIgnore(['code' => 'customer', 'name' => 'Customer', 'description' => self::DESCRIPTIONS['customer'], 'is_system' => true, 'is_active' => true, 'is_staff' => false]);
            $roleId = DB::table('roles')->where('code', 'customer')->value('id');
            foreach (DB::table('permissions')->whereIn('code', self::CUSTOMER)->pluck('id') as $permissionId) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }

        Role::forgetCache();
    }

    public function down(): void
    {
        DB::table('roles')->where('code', 'customer')->delete(); // its grants go with it (cascade)

        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn(['description', 'is_active', 'is_staff']);
        });

        Role::forgetCache();
    }
};
