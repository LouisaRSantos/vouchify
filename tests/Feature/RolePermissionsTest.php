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
        $this->assertNotContains('requests.file', $logistics['grants']);
    }

    public function test_switching_on_and_off_changes_the_role_clears_its_cache_and_logs_it(): void
    {
        $this->setGrant('logistics', 'requests.file', true)->assertOk()->assertJsonPath('changed', true);
        $this->assertContains('requests.file', Role::cached($this->roleId('logistics'))['permissions']);

        $log = ActivityLog::where('action', 'role.permission_changed')->first();
        $this->assertSame($this->roleId('logistics'), $log->subject_id);
        $this->assertSame(['permission' => 'requests.file', 'before' => false, 'after' => true], $log->meta);

        $this->setGrant('logistics', 'requests.file', false)->assertOk()->assertJsonPath('changed', true);
        $this->assertNotContains('requests.file', Role::cached($this->roleId('logistics'))['permissions']);
        $this->assertSame(2, ActivityLog::where('action', 'role.permission_changed')->count());
    }

    public function test_asking_for_the_state_it_is_already_in_changes_nothing_and_logs_nothing(): void
    {
        $this->setGrant('logistics', 'requests.approve', true)->assertOk()->assertJsonPath('changed', false);
        $this->setGrant('logistics', 'requests.file', false)->assertOk()->assertJsonPath('changed', false);

        $this->assertSame(0, ActivityLog::where('action', 'role.permission_changed')->count());
    }

    public function test_your_own_role_keeps_users_manage_but_other_switches_can_go(): void
    {
        $this->setGrant('admin', 'users.manage', false, 1)->assertStatus(422);
        $this->assertContains('users.manage', Role::cached($this->roleId('admin'))['permissions']);

        $this->setGrant('admin', 'logs.view', false)->assertOk()->assertJsonPath('changed', true);
    }

    public function test_an_unknown_permission_is_refused_and_an_unknown_role_is_a_404(): void
    {
        $this->setGrant('logistics', 'made.up', true, 1)->assertStatus(422);

        $admin = $this->as('admin');
        $admin->putJson('/api/team/roles/9999/permissions/requests.file', ['allowed' => true])->assertNotFound();
        $admin->putJson('/api/team/roles/'.$this->roleId('logistics').'/permissions/requests.file', [])->assertStatus(422);
    }

    public function test_only_users_manage_may_use_it(): void
    {
        $id = $this->roleId('logistics');

        $this->as('account_specialist')->getJson('/api/team/roles')->assertForbidden();
        $this->as('logistics')->putJson("/api/team/roles/{$id}/permissions/requests.file", ['allowed' => true])->assertForbidden();
        $this->assertSame(0, ActivityLog::where('action', 'role.permission_changed')->count());
    }

    public function test_a_signed_out_visitor_gets_a_401(): void
    {
        $this->getJson('/api/team/roles')->assertUnauthorized();
    }
}
