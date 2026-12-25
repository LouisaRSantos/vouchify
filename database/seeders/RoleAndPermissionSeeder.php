<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class RoleAndPermissionSeeder extends Seeder
{
    /** @var array<string, array{string, string}> code => [name, group] */
    public const PERMISSIONS = [
        'dashboard.view' => ['View the Dashboard', 'Work'],
        'requests.view' => ['View requests', 'Work'],
        'requests.add' => ['File requests for a customer', 'Work'],
        'requests.edit' => ['Fix and resend returned requests', 'Work'],
        'requests.endorse' => ['Endorse or return requests', 'Work'],
        'requests.approve' => ['Approve requests', 'Work'],
        'requests.every' => ['See every customer\'s requests', 'Work'],
        'requests.close' => ['Reject and reopen requests', 'Work'],
        'vouchers.view' => ['View vouchers', 'Work'],
        'vouchers.resend' => ['Resend voucher emails', 'Work'],
        'vouchers.check' => ['Mark flagged vouchers as checked', 'Work'],
        'customers.view' => ['View customers', 'Work'],
        'customers.edit' => ['Map BOS codes to customers', 'Work'],
        'ras.view' => ['View RA records', 'Work'],
        'ras.edit' => ['Edit RA records', 'Work'],
        'items.view' => ['View items', 'Reference data'],
        'items.sync' => ['Sync items from BOS', 'Reference data'],
        'issues.view' => ['View issue types', 'Reference data'],
        'issues.add' => ['Add issue types', 'Reference data'],
        'issues.edit' => ['Edit issue types', 'Reference data'],
        'reasons.view' => ['View return reasons', 'Reference data'],
        'reasons.add' => ['Add return reasons', 'Reference data'],
        'reasons.edit' => ['Edit return reasons', 'Reference data'],
        'settings.view' => ['View system settings', 'System'],
        'settings.edit' => ['Change system settings', 'System'],
        'settings.run' => ['Run jobs and test connections', 'System'],
        'users.view' => ['View users', 'System'],
        'users.add' => ['Add users', 'System'],
        'users.edit' => ['Edit users', 'System'],
        'roles.view' => ['View roles and permissions', 'System'],
        'roles.add' => ['Add roles', 'System'],
        'roles.edit' => ['Change what each role can do', 'System'],
        'logs.view' => ['View audit logs', 'System'],
        'api.view' => ['View API logs', 'System'],
    ];

    /** @var array<string, array{string, list<string>|null, string, bool}> code => [name, default grants; null = all, description, staff?] */
    private const ROLES = [
        'admin' => ['Admin', null, 'Runs the system: settings, users, roles and reference data.', true],
        'account_specialist' => ['Account Specialist', [
            'requests.view', 'requests.add', 'requests.edit', 'requests.endorse', 'requests.approve', 'vouchers.view', 'vouchers.resend', 'ras.view', 'ras.edit',
        ], 'Checks each claim and its proof, then endorses it or sends it back.', true],
        'logistics' => ['Logistics', ['requests.view', 'requests.every', 'requests.approve', 'vouchers.view'], 'Checks the DR against the ERP and approves the voucher amount.', true],
        // customers are not users (own table and sign-in, slice 30): this role only holds what they may do (PermissionRules::CUSTOMER)
        'customer' => ['Customer', ['requests.view', 'requests.add', 'requests.edit', 'vouchers.view'], 'Files claims and sees only their own orders and vouchers.', false],
    ];

    /**
     * Safe to run twice. Permissions are kept in step with this list. A role gets its default grants when it is
     * first created, and a permission that is new gets granted once to the roles whose defaults include it. A re-run
     * never undoes an admin's changes.
     */
    public function run(): void
    {
        $ids = [];
        $new = [];
        foreach (self::PERMISSIONS as $code => [$name, $group]) {
            $permission = Permission::updateOrCreate(['code' => $code], ['name' => $name, 'group' => $group]);
            $ids[$code] = $permission->id;
            if ($permission->wasRecentlyCreated) {
                $new[] = $code;
            }
        }

        foreach (self::ROLES as $code => [$name, $grants, $description, $staff]) {
            $role = Role::firstOrCreate(['code' => $code], ['name' => $name, 'description' => $description, 'is_system' => true, 'is_staff' => $staff]);

            if ($role->wasRecentlyCreated) {
                $role->permissions()->sync($grants === null ? array_values($ids) : array_map(fn (string $c) => $ids[$c], $grants));
            } else {
                // a permission added after this role was created
                $added = array_filter($new, fn (string $c) => $grants === null || in_array($c, $grants, true));
                $role->permissions()->syncWithoutDetaching(array_map(fn (string $c) => $ids[$c], $added));
            }
        }

        // permission checks read a cached copy of each role's permissions
        Role::forgetCache();
    }
}
