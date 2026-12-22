<?php

use App\Models\Role;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 18a. The flat codes become `page.action` codes, per role, so nobody gains or loses a thing: a role gets the new
 * codes of every old code it held, then the old codes go. Codes that keep their name (requests.approve, requests.close,
 * vouchers.view, logs.view) are left alone. A fresh install has no roles yet: the seeder sets it up.
 */
return new class extends Migration
{
    private const MAP = [
        'requests.file' => ['requests.add', 'requests.edit'], // edit is Fix and resend
        'requests.verify' => ['requests.endorse'],
        'requests.view_all' => ['requests.view', 'requests.every'],
        'requests.view_own' => ['requests.view'],
        'ra.manage' => ['ras.view', 'ras.edit'],
        'customers.manage' => ['customers.view', 'customers.edit'],
        'reference.manage' => ['issues.view', 'issues.add', 'issues.edit', 'reasons.view', 'reasons.add', 'reasons.edit'],
        'users.manage' => ['users.view', 'users.add', 'users.edit', 'roles.view', 'roles.edit', 'dashboard.view'],
        'settings.manage' => ['settings.view', 'settings.edit'],
    ];

    public function up(): void
    {
        $held = DB::table('role_permissions as rp')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->whereIn('p.code', array_keys(self::MAP))
            ->get(['rp.role_id', 'p.code']);

        // A fresh install has no roles: the seeder creates the new codes. Only the old rows are cleared.
        $install = DB::table('roles')->exists();

        DB::transaction(function () use ($held, $install) {
            if ($install) {
                foreach (array_unique(array_merge(...array_values(self::MAP))) as $code) {
                    [$name, $group] = RoleAndPermissionSeeder::PERMISSIONS[$code] ?? [$code, 'Work'];
                    DB::table('permissions')->insertOrIgnore(['code' => $code, 'name' => $name, 'group' => $group]);
                }
            }
            $ids = DB::table('permissions')->pluck('id', 'code');

            foreach ($held as $row) {
                foreach (self::MAP[$row->code] as $new) {
                    DB::table('role_permissions')->insertOrIgnore(['role_id' => $row->role_id, 'permission_id' => $ids[$new]]);
                }
            }

            $old = DB::table('permissions')->whereIn('code', array_keys(self::MAP))->pluck('id');
            DB::table('role_permissions')->whereIn('permission_id', $old)->delete();
            DB::table('permissions')->whereIn('id', $old)->delete();
        });

        Role::forgetCache();
    }

    /** Not reversible: two old codes (view_all, view_own) became one code plus a scope, so a rollback would be a guess. */
    public function down(): void
    {
        throw new RuntimeException('The detailed permissions migration cannot be rolled back.');
    }
};
