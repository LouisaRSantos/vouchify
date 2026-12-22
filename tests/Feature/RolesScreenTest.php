<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Support\PermissionRules;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The Roles screen (slice 22a): /roles, GET /api/roles, and the Customer role beside the staff roles. */
class RolesScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function roleId(string $code): int
    {
        return Role::where('code', $code)->value('id');
    }

    private function as(string $role): static
    {
        $user = User::factory()->create(['role_id' => $this->roleId($role)]);
        Role::cached($user->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function role(string $code): array
    {
        return collect($this->as('admin')->getJson('/api/roles')->json('roles'))->firstWhere('code', $code);
    }

    public function test_the_page_is_a_shell_with_one_query(): void
    {
        $admin = $this->as('admin');

        $this->assertMaxQueries(1, fn () => $admin->get('/roles')->assertOk()->assertSee('x-data="roles"', false));
    }

    public function test_the_list_is_two_queries_with_every_role_and_its_people(): void
    {
        foreach (['a', 'b', 'c'] as $n) {
            Customer::create(['name' => $n, 'email' => $n.'@example.test']);
        }
        User::factory()->create(['role_id' => $this->roleId('logistics')]);
        User::factory()->create(['role_id' => $this->roleId('logistics'), 'is_active' => false]);
        $admin = $this->as('admin');

        $r = $this->assertMaxQueries(2, fn () => $admin->getJson('/api/roles')->assertOk());

        $r->assertJsonCount(4, 'roles')->assertJsonPath('can.edit', true)->assertJsonPath('can.add', true);
        $roles = collect($r->json('roles'))->keyBy('code');
        $this->assertSame(['admin', 'account_specialist', 'logistics', 'customer'], $roles->keys()->all());
        $this->assertSame(1, $roles['admin']['people']);
        $this->assertSame(1, $roles['logistics']['people']); // the turned-off one is not counted
        $this->assertSame(3, $roles['customer']['people']); // the Customer role counts customers
        $this->assertSame('Checks the DR against the ERP and approves the voucher amount.', $roles['logistics']['description']);
        $this->assertContains('requests.approve', $roles['logistics']['grants']);
        $this->assertContains('requests.view', $roles['logistics']['locked']);
        $this->assertContains('users.edit', $roles['admin']['locked']);
        $this->assertNull($roles['admin']['allowed']);
    }

    public function test_every_permission_is_listed_on_the_screen_exactly_once(): void
    {
        $listed = collect(config('roles.groups'))->flatMap(fn ($g) => $g['pages'])->flatMap(
            fn ($p) => [...array_map(fn ($a) => $p['key'].'.'.$a, $p['actions']), ...array_map(fn ($x) => $p['key'].'.'.$x, array_keys($p['extras']))],
        );

        $this->assertEqualsCanonicalizing(array_keys(RoleAndPermissionSeeder::PERMISSIONS), $listed->all());
        $this->assertSame($listed->count(), $listed->unique()->count());
    }

    public function test_the_customer_role_is_not_staff_and_holds_only_its_short_list(): void
    {
        $customer = $this->role('customer');

        $this->assertFalse($customer['staff']);
        $this->assertEqualsCanonicalizing(PermissionRules::CUSTOMER, $customer['grants']);
        $this->assertEqualsCanonicalizing(PermissionRules::CUSTOMER, $customer['allowed']);
        $this->assertContains('requests.view', $customer['locked']);
        $this->assertTrue($this->role('admin')['staff']);
    }

    public function test_a_customer_box_inside_its_list_can_be_switched_and_one_outside_cannot_be_granted(): void
    {
        $id = $this->roleId('customer');
        $admin = $this->as('admin');

        $this->assertMaxQueries(3, fn () => $admin->putJson("/api/roles/{$id}/permissions/requests.add", ['allowed' => false])->assertOk()->assertJsonPath('changed', true));
        $this->assertNotContains('requests.add', $this->role('customer')['grants']);
        $admin->putJson("/api/roles/{$id}/permissions/requests.add", ['allowed' => true])->assertOk()->assertJsonPath('changed', true);

        // outside the list: nothing is written and nothing is logged, though the call itself is answered
        foreach (['requests.endorse', 'requests.approve', 'requests.every', 'settings.view', 'users.edit', 'vouchers.resend'] as $code) {
            $before = ActivityLog::count();
            $admin->putJson("/api/roles/{$id}/permissions/{$code}", ['allowed' => true])->assertOk()->assertJsonPath('changed', false);
            $this->assertSame($before, ActivityLog::count());
        }
        $this->assertEqualsCanonicalizing(PermissionRules::CUSTOMER, $this->role('customer')['grants']);

        // requests.view stays on for a customer, as for everyone
        $admin->putJson("/api/roles/{$id}/permissions/requests.view", ['allowed' => false])->assertStatus(422);
    }

    public function test_turning_a_customer_page_off_removes_its_other_boxes(): void
    {
        $id = $this->roleId('customer');

        $this->as('admin')->putJson("/api/roles/{$id}/permissions/vouchers.view", ['allowed' => false])->assertOk()->assertJsonPath('changed', true);

        $this->assertNotContains('vouchers.view', $this->role('customer')['grants']);
    }

    public function test_a_viewer_sees_the_roles_but_cannot_change_them(): void
    {
        $role = Role::create(['code' => 'viewer', 'name' => 'Viewer', 'is_system' => false]);
        $role->permissions()->attach(DB::table('permissions')->whereIn('code', ['requests.view', 'roles.view'])->pluck('id'));
        $user = User::factory()->create(['role_id' => $role->id]);
        Role::cached($role->id);
        app('auth')->forgetGuards();
        $viewer = $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);

        $viewer->get('/roles')->assertOk();
        $viewer->getJson('/api/roles')->assertOk()->assertJsonPath('can.edit', false)->assertJsonPath('can.add', false);
        $viewer->putJson('/api/roles/'.$this->roleId('logistics').'/permissions/requests.add', ['allowed' => true])->assertForbidden();
    }

    public function test_the_old_team_page_is_gone_and_the_nav_points_to_roles(): void
    {
        $admin = $this->as('admin');

        $admin->get('/team')->assertNotFound();
        $admin->getJson('/api/team/roles')->assertNotFound();
        $admin->putJson('/api/team/roles/1/permissions/logs.view', ['allowed' => true])->assertNotFound();
        $this->assertContains('/roles', $admin->getJson('/api/me')->json('pages.*.url'));
    }

    public function test_the_users_list_leaves_the_customer_role_out(): void
    {
        $admin = $this->as('admin');

        $r = $this->assertMaxQueries(3, fn () => $admin->getJson('/api/users')->assertOk());

        $this->assertSame(['admin', 'account_specialist', 'logistics'], collect($r->json('roles'))->pluck('code')->all());
        $this->assertNotEmpty($r->json('roles.0.description'));
    }

    public function test_a_person_cannot_be_given_the_customer_role(): void
    {
        $customer = $this->roleId('customer');
        $admin = $this->as('admin');

        $this->assertMaxQueries(3, fn () => $admin->postJson('/api/users', ['name' => 'Eve', 'email' => 'eve@example.test', 'role_id' => $customer, 'invite' => true])
            ->assertStatus(422)->assertJsonPath('errors.role_id.0', 'Pick a role.'));
        $this->assertDatabaseMissing('users', ['email' => 'eve@example.test']);

        $ana = User::factory()->create(['role_id' => $this->roleId('logistics')]);
        $before = ActivityLog::count();
        $this->assertMaxQueries(3, fn () => $admin->patchJson("/api/users/{$ana->id}", ['role_id' => $customer])->assertStatus(422)->assertJsonPath('errors.role_id.0', 'Pick a role.'));
        $this->assertSame($this->roleId('logistics'), $ana->fresh()->role_id);
        $this->assertSame($before, ActivityLog::count());

        // a staff role still works, in 3 queries
        $this->assertMaxQueries(3, fn () => $admin->patchJson("/api/users/{$ana->id}", ['role_id' => $this->roleId('account_specialist')])->assertOk());
        $this->assertSame($this->roleId('account_specialist'), $ana->fresh()->role_id);
    }
}
