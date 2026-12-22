<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** What each role can do (slice 14b): GET /api/team/roles, PUT /api/team/roles/{role}/permissions/{code}. */
class RolePermissionsTest extends TestCase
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

    private function setGrant(string $role, string $code, bool $allowed, int $max = 3)
    {
        $id = $this->roleId($role);
        $admin = $this->as('admin');

        return $this->assertMaxQueries($max, fn () => $admin->putJson("/api/team/roles/{$id}/permissions/{$code}", ['allowed' => $allowed]));
    }

    public function test_the_matrix_lists_every_role_and_permission_in_3_queries(): void
    {
        $admin = $this->as('admin');

        $r = $this->assertMaxQueries(3, fn () => $admin->getJson('/api/team/roles')->assertOk());

        $r->assertJsonCount(3, 'roles')->assertJsonCount(count(RoleAndPermissionSeeder::PERMISSIONS), 'permissions');
        $logistics = collect($r->json('roles'))->firstWhere('name', 'Logistics');
        $this->assertContains('requests.approve', $logistics['grants']);
        $this->assertNotContains('requests.add', $logistics['grants']);
        $this->assertContains('requests.view', $logistics['locked']);
        $this->assertNotContains('users.edit', $logistics['locked']);
        $this->assertContains('users.edit', collect($r->json('roles'))->firstWhere('name', 'Admin')['locked']);
    }

    public function test_switching_on_and_off_changes_the_role_clears_its_cache_and_logs_it(): void
    {
        $this->setGrant('logistics', 'requests.add', true)->assertOk()->assertJsonPath('changed', true);
        $this->assertContains('requests.add', Role::cached($this->roleId('logistics'))['permissions']);

        $log = ActivityLog::where('action', 'role.permission_changed')->first();
        $this->assertSame($this->roleId('logistics'), $log->subject_id);
        $this->assertSame(['permission' => 'requests.add', 'before' => false, 'after' => true], $log->meta);

        $this->setGrant('logistics', 'requests.add', false)->assertOk()->assertJsonPath('changed', true);
        $this->assertNotContains('requests.add', Role::cached($this->roleId('logistics'))['permissions']);
        $this->assertSame(2, ActivityLog::where('action', 'role.permission_changed')->count());
    }

    public function test_asking_for_the_state_it_is_already_in_changes_nothing_and_logs_nothing(): void
    {
        $this->setGrant('logistics', 'requests.approve', true)->assertOk()->assertJsonPath('changed', false);
        $this->setGrant('logistics', 'requests.add', false)->assertOk()->assertJsonPath('changed', false);

        $this->assertSame(0, ActivityLog::where('action', 'role.permission_changed')->count());
    }

    public function test_the_admin_role_keeps_users_roles_and_settings_and_nobody_loses_requests_view(): void
    {
        foreach (['users.view', 'users.edit', 'roles.view', 'roles.edit', 'settings.view', 'settings.edit'] as $code) {
            $this->setGrant('admin', $code, false, 2)->assertStatus(422); // 2: the Admin role's id, read once
            $this->assertContains($code, Role::cached($this->roleId('admin'))['permissions']);
        }
        $this->setGrant('logistics', 'requests.view', false, 1)->assertStatus(422);
        $this->setGrant('account_specialist', 'requests.view', false, 1)->assertStatus(422);

        $this->setGrant('admin', 'logs.view', false)->assertOk()->assertJsonPath('changed', true);
        $this->setGrant('logistics', 'users.edit', true)->assertOk(); // another role's boxes are free
        $this->setGrant('logistics', 'users.edit', false)->assertOk()->assertJsonPath('changed', true);
        $this->assertSame(0, ActivityLog::where('action', 'role.permission_changed')->where('meta->permission', 'users.view')->count());
    }

    public function test_granting_an_action_also_grants_its_view_and_revoking_view_takes_the_page_with_it(): void
    {
        $id = $this->roleId('logistics');

        $this->setGrant('logistics', 'customers.edit', true)->assertOk()->assertJsonPath('changed', true)->assertJsonPath('also', ['customers.view']);
        $this->assertEqualsCanonicalizing(['customers.edit', 'customers.view'], array_values(array_intersect(Role::cached($id)['permissions'], ['customers.edit', 'customers.view'])));
        $this->assertSame(['permission' => 'customers.edit', 'before' => false, 'after' => true, 'rows' => 2], ActivityLog::latest('id')->first()->meta);

        $this->setGrant('logistics', 'customers.view', false)->assertOk()->assertJsonPath('changed', true)->assertJsonPath('also', ['customers.edit']);
        $this->assertSame([], array_values(array_intersect(Role::cached($id)['permissions'], ['customers.edit', 'customers.view'])));

        // turning an action off leaves View alone
        $this->setGrant('logistics', 'customers.edit', true);
        $this->setGrant('logistics', 'customers.edit', false)->assertOk()->assertJsonPath('also', []);
        $this->assertContains('customers.view', Role::cached($id)['permissions']);

        // a grant of View alone adds only View
        $this->setGrant('logistics', 'ras.view', true)->assertOk()->assertJsonPath('also', []);
    }

    public function test_an_unknown_permission_is_refused_and_an_unknown_role_is_a_404(): void
    {
        $this->setGrant('logistics', 'made.up', true, 1)->assertStatus(422);

        $admin = $this->as('admin');
        $admin->putJson('/api/team/roles/9999/permissions/requests.add', ['allowed' => true])->assertNotFound();
        $admin->putJson('/api/team/roles/'.$this->roleId('logistics').'/permissions/requests.add', [])->assertStatus(422);
    }

    public function test_only_roles_view_and_roles_edit_may_use_it(): void
    {
        $id = $this->roleId('logistics');

        $this->as('account_specialist')->getJson('/api/team/roles')->assertForbidden();
        $this->as('logistics')->putJson("/api/team/roles/{$id}/permissions/requests.add", ['allowed' => true])->assertForbidden();
        $this->assertSame(0, ActivityLog::where('action', 'role.permission_changed')->count());
    }

    public function test_a_signed_out_visitor_gets_a_401(): void
    {
        $this->getJson('/api/team/roles')->assertUnauthorized();
    }
}
