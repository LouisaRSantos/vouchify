<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class RoleAndPermissionSeeder extends Seeder
{
    /** @var array<string, array{string, string}> code => [name, group] */
    public const PERMISSIONS = [
        'requests.file' => ['File requests for a customer', 'Work'],
        'requests.verify' => ['Verify requests', 'Work'],
        'requests.approve' => ['Approve requests', 'Work'],
        'requests.view_all' => ['View all requests', 'Work'],
        'requests.view_own' => ['View requests assigned to them', 'Work'],
        'requests.close' => ['Reject and reopen requests', 'Work'],
        'vouchers.view' => ['View vouchers', 'Work'],
        'ra.manage' => ['Manage RA requests', 'Work'],
        'customers.manage' => ['Manage customers', 'Reference data'],
        'reference.manage' => ['Manage reference data', 'Reference data'],
        'users.manage' => ['Manage users and roles', 'System'],
        'settings.manage' => ['Change system settings', 'System'],
        'logs.view' => ['View activity logs', 'System'],
    ];

    /** @var array<string, array{string, list<string>|null}> code => [name, default grants; null = all] */
    private const ROLES = [
        'admin' => ['Admin', null],
        'account_specialist' => ['Account Specialist', [
            'requests.file', 'requests.verify', 'requests.approve', 'requests.view_own', 'vouchers.view', 'ra.manage',
        ]],
        'logistics' => ['Logistics', ['requests.approve', 'requests.view_all', 'vouchers.view']],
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

        foreach (self::ROLES as $code => [$name, $grants]) {
            $role = Role::firstOrCreate(['code' => $code], ['name' => $name, 'is_system' => true]);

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
