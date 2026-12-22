<?php

namespace Tests\Feature;

use App\Models\Role;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Slice 22a on an install that already has roles: the migration adds the columns, the descriptions and the Customer role. */
class RolesMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_existing_install_gets_descriptions_and_a_customer_role_with_its_four_grants(): void
    {
        Cache::flush();
        $this->seed(RoleAndPermissionSeeder::class);
        $migration = require database_path('migrations/2026_12_22_000012_add_description_active_staff_to_roles.php');

        // the install as slice 21 left it: three roles, no description, no customer role
        $migration->down();
        $this->assertFalse(DB::getSchemaBuilder()->hasColumn('roles', 'is_staff'));
        $this->assertSame(0, DB::table('roles')->where('code', 'customer')->count());

        $migration->up();

        $this->assertSame(4, DB::table('roles')->count());
        $this->assertSame('Runs the system: settings, users, roles and reference data.', DB::table('roles')->where('code', 'admin')->value('description'));
        $customer = DB::table('roles')->where('code', 'customer')->first();
        $this->assertEquals([0, 1, 1], [$customer->is_staff, $customer->is_active, $customer->is_system]);
        $this->assertEqualsCanonicalizing(['requests.view', 'requests.add', 'requests.edit', 'vouchers.view'], Role::find($customer->id)->permissions()->pluck('code')->all());
        $this->assertEquals(1, DB::table('roles')->where('code', 'logistics')->value('is_staff'));
    }

    public function test_the_role_crud_migration_gives_roles_add_to_admin_only_and_makes_the_name_unique(): void
    {
        Cache::flush();
        $this->seed(RoleAndPermissionSeeder::class);
        $migration = require database_path('migrations/2026_12_22_000013_add_roles_add_permission_and_unique_role_name.php');

        // the install as slice 22a left it: no roles.add
        $migration->down();
        $this->assertSame(0, DB::table('permissions')->where('code', 'roles.add')->count());

        $migration->up();

        $holders = DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->join('roles', 'roles.id', '=', 'role_permissions.role_id')->where('permissions.code', 'roles.add')->pluck('roles.code')->all();
        $this->assertSame(['admin'], $holders);

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('roles')->insert(['code' => 'copy', 'name' => 'Admin', 'is_system' => false, 'is_active' => true, 'is_staff' => true]);
    }
}
