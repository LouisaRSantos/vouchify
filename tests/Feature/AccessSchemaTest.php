<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccessSchemaTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> */
    private function grants(string $roleCode): array
    {
        return Role::where('code', $roleCode)->firstOrFail()
            ->permissions()->orderBy('code')->pluck('code')->all();
    }

    public function test_seeder_creates_roles_permissions_and_default_grants(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $this->assertSame(['account_specialist', 'admin', 'customer', 'logistics'], Role::orderBy('code')->pluck('code')->all());
        $this->assertSame(0, Role::where('is_system', false)->count());
        $this->assertSame(count(RoleAndPermissionSeeder::PERMISSIONS), Permission::count());
        $this->assertSame(Permission::orderBy('code')->pluck('code')->all(), $this->grants('admin'));
        $this->assertSame(
            ['ras.edit', 'ras.view', 'requests.add', 'requests.approve', 'requests.edit', 'requests.endorse', 'requests.view', 'vouchers.resend', 'vouchers.view'],
            $this->grants('account_specialist'),
        );
        $this->assertSame(['requests.approve', 'requests.every', 'requests.view', 'vouchers.view'], $this->grants('logistics'));
    }

    public function test_seeder_can_run_twice_without_duplicates(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(RoleAndPermissionSeeder::class);

        $this->assertSame(4, Role::count());
        $this->assertSame(count(RoleAndPermissionSeeder::PERMISSIONS), Permission::count());
        $this->assertSame(count(RoleAndPermissionSeeder::PERMISSIONS) + 9 + 4 + 4, DB::table('role_permissions')->count()); // admin, Account Specialist, Logistics, Customer
    }

    public function test_a_permission_added_later_is_granted_once_to_the_roles_that_default_to_it(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        Permission::where('code', 'requests.add')->delete(); // as on an install made before it existed

        $this->seed(RoleAndPermissionSeeder::class);

        $this->assertContains('requests.add', $this->grants('admin'));
        $this->assertContains('requests.add', $this->grants('account_specialist'));
        $this->assertNotContains('requests.add', $this->grants('logistics'));
    }

    public function test_a_removed_permission_is_not_granted_again_on_reseed(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $logistics = Role::where('code', 'logistics')->firstOrFail();
        $logistics->permissions()->detach(Permission::where('code', 'vouchers.view')->value('id'));

        $this->seed(RoleAndPermissionSeeder::class);

        $this->assertSame(['requests.approve', 'requests.every', 'requests.view'], $this->grants('logistics'));
    }

    public function test_reseed_fixes_a_permission_name_but_keeps_a_renamed_role(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        Permission::where('code', 'logs.view')->update(['name' => 'wrong']);
        Role::where('code', 'logistics')->update(['name' => 'Warehouse']);

        $this->seed(RoleAndPermissionSeeder::class);

        $this->assertSame('View audit logs', Permission::where('code', 'logs.view')->value('name'));
        $this->assertSame('Warehouse', Role::where('code', 'logistics')->value('name'));
    }

    public function test_role_code_must_be_unique(): void
    {
        Role::factory()->create(['code' => 'dup']);

        $this->expectException(UniqueConstraintViolationException::class);
        Role::factory()->create(['code' => 'dup']);
    }

    public function test_permission_code_must_be_unique(): void
    {
        Permission::create(['code' => 'a.b', 'name' => 'A', 'group' => 'Work']);

        $this->expectException(UniqueConstraintViolationException::class);
        Permission::create(['code' => 'a.b', 'name' => 'B', 'group' => 'Work']);
    }

    public function test_a_role_cannot_hold_the_same_permission_twice(): void
    {
        $role = Role::factory()->create();
        $permission = Permission::create(['code' => 'a.b', 'name' => 'A', 'group' => 'Work']);
        $role->permissions()->attach($permission->id);

        $this->expectException(UniqueConstraintViolationException::class);
        $role->permissions()->attach($permission->id);
    }

    public function test_a_user_needs_a_role(): void
    {
        $this->expectException(QueryException::class);
        User::factory()->create(['role_id' => null]);
    }

    public function test_user_factory_gives_an_active_user_with_a_role(): void
    {
        $user = User::factory()->create();

        $this->assertTrue($user->fresh()->is_active);
        $this->assertNull($user->fresh()->last_login_at);
        $this->assertInstanceOf(Role::class, $user->role);
    }

    public function test_the_app_runs_on_manila_time(): void
    {
        $this->assertSame('Asia/Manila', config('app.timezone'));
        $this->assertSame('+08:00', config('database.connections.mysql.timezone'));
    }
}
