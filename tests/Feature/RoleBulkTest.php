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

/** Select all (slice 22c): PUT /api/roles/{role}/permissions, many boxes in one request. */
class RoleBulkTest extends TestCase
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
        Role::adminId(); // cached for good in production
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    /** @return list<string> */
    private function held(int $role): array
    {
        return Role::find($role)->permissions()->pluck('code')->sort()->values()->all();
    }

    private function newRole(): int
    {
        return Role::factory()->create()->id;
    }

    public function test_a_grant_turns_them_on_and_adds_each_pages_view(): void
    {
        $role = $this->newRole();

        $admin = $this->as('admin');

        $r = $this->assertMaxQueries(3, fn () => $admin->putJson("/api/roles/{$role}/permissions", ['allowed' => true, 'codes' => ['issues.add', 'issues.edit', 'items.sync']])->assertOk());

        $this->assertSame(['issues.add', 'issues.edit', 'issues.view', 'items.sync', 'items.view'], $this->held($role));
        $this->assertSame(5, $r->json('changed'));
        $this->assertEqualsCanonicalizing(['issues.add', 'issues.edit', 'issues.view', 'items.sync', 'items.view'], $r->json('codes'));
    }

    public function test_asking_again_changes_nothing_and_writes_no_log_row(): void
    {
        $role = $this->newRole();
        $admin = $this->as('admin');
        $admin->putJson("/api/roles/{$role}/permissions", ['allowed' => true, 'codes' => ['issues.add']])->assertOk();

        $r = $this->assertMaxQueries(2, fn () => $admin->putJson("/api/roles/{$role}/permissions", ['allowed' => true, 'codes' => ['issues.add', 'issues.view']])->assertOk());

        $this->assertSame(0, $r->json('changed'));
        $this->assertSame(1, ActivityLog::where('action', 'role.permission_changed')->count());
    }

    public function test_one_log_row_holds_the_codes_and_the_row_count(): void
    {
        $role = $this->newRole();

        $this->as('admin')->putJson("/api/roles/{$role}/permissions", ['allowed' => true, 'codes' => ['issues.add', 'issues.edit']])->assertOk();

        $log = ActivityLog::where('action', 'role.permission_changed')->sole();
        $this->assertSame($role, $log->subject_id);
        $this->assertEqualsCanonicalizing(['issues.add', 'issues.edit', 'issues.view'], $log->meta['permission']);
        $this->assertSame([false, true, 3], [$log->meta['before'], $log->meta['after'], $log->meta['rows']]);
    }

    public function test_a_view_in_a_revoke_takes_its_page_with_it(): void
    {
        $role = $this->newRole();
        $admin = $this->as('admin');
        $admin->putJson("/api/roles/{$role}/permissions", ['allowed' => true, 'codes' => ['issues.add', 'issues.edit', 'items.sync', 'reasons.add']])->assertOk();

        $r = $this->assertMaxQueries(3, fn () => $admin->putJson("/api/roles/{$role}/permissions", ['allowed' => false, 'codes' => ['issues.view', 'items.sync']])->assertOk());

        $this->assertSame(['items.view', 'reasons.add', 'reasons.view'], $this->held($role)); // issues went whole; items lost only Edit
        $this->assertSame(4, $r->json('changed'));
        $this->assertEqualsCanonicalizing(['issues.view', 'issues.add', 'issues.edit', 'items.sync'], array_intersect($r->json('codes'), ['issues.view', 'issues.add', 'issues.edit', 'items.sync']));
    }

    public function test_a_locked_code_is_skipped_not_refused(): void
    {
        $role = $this->newRole();
        $admin = $this->as('admin');
        $admin->putJson("/api/roles/{$role}/permissions", ['allowed' => true, 'codes' => ['requests.add', 'requests.edit']])->assertOk();

        $r = $admin->putJson("/api/roles/{$role}/permissions", ['allowed' => false, 'codes' => ['requests.view', 'requests.add']])->assertOk();

        $this->assertSame(['requests.edit', 'requests.view'], $this->held($role)); // the locked View stayed, and so the page stayed
        $this->assertNotContains('requests.view', $r->json('codes'));
        $this->assertSame(1, $r->json('changed'));
    }

    public function test_the_admin_role_keeps_what_keeps_the_system_running(): void
    {
        $admin = $this->roleId('admin');

        $this->as('admin')->putJson("/api/roles/{$admin}/permissions", ['allowed' => false, 'codes' => ['users.view', 'roles.edit', 'settings.view', 'issues.view']])->assertOk();

        $held = $this->held($admin);
        $this->assertContains('users.view', $held);
        $this->assertContains('users.edit', $held);
        $this->assertContains('roles.edit', $held);
        $this->assertContains('settings.view', $held);
        $this->assertNotContains('issues.view', $held);
        $this->assertNotContains('issues.add', $held);
    }

    public function test_the_customer_role_only_takes_its_four(): void
    {
        $customer = $this->roleId('customer');

        $this->as('admin')->putJson("/api/roles/{$customer}/permissions", ['allowed' => false, 'codes' => ['requests.add', 'requests.edit', 'vouchers.view']])->assertOk();
        $this->assertSame(['requests.view'], $this->held($customer));

        $r = $this->as('admin')->putJson("/api/roles/{$customer}/permissions", ['allowed' => true, 'codes' => ['requests.add', 'vouchers.view', 'issues.add', 'users.edit']])->assertOk();

        $this->assertSame(['requests.add', 'requests.view', 'vouchers.view'], $this->held($customer));
        $this->assertSame(2, $r->json('changed'));
    }

    public function test_an_unknown_code_or_a_bad_list_is_refused_and_nothing_is_written(): void
    {
        $role = $this->newRole();
        $admin = $this->as('admin');

        $admin->putJson("/api/roles/{$role}/permissions", ['allowed' => true, 'codes' => ['issues.add', 'issues.delete']])->assertStatus(422)->assertJsonPath('message', 'Unknown permission.');
        $admin->putJson("/api/roles/{$role}/permissions", ['allowed' => true, 'codes' => []])->assertStatus(422);
        $admin->putJson("/api/roles/{$role}/permissions", ['allowed' => true])->assertStatus(422);
        $admin->putJson("/api/roles/{$role}/permissions", ['codes' => ['issues.add']])->assertStatus(422);
        $admin->putJson("/api/roles/{$role}/permissions", ['allowed' => true, 'codes' => array_fill(0, 101, 'issues.add')])->assertStatus(422);

        $this->assertSame([], $this->held($role));
        $this->assertSame(0, ActivityLog::where('action', 'role.permission_changed')->count());
    }

    public function test_an_unknown_role_is_not_found(): void
    {
        $this->as('admin')->putJson('/api/roles/999999/permissions', ['allowed' => true, 'codes' => ['issues.add']])->assertNotFound();
    }

    public function test_it_needs_roles_edit(): void
    {
        $role = $this->newRole();

        $this->as('account_specialist')->putJson("/api/roles/{$role}/permissions", ['allowed' => true, 'codes' => ['issues.add']])->assertForbidden();
        $this->assertSame([], $this->held($role));
    }

    public function test_the_role_cache_is_cleared(): void
    {
        $role = $this->newRole();
        Role::cached($role); // warm

        $this->as('admin')->putJson("/api/roles/{$role}/permissions", ['allowed' => true, 'codes' => ['issues.add']])->assertOk();

        $this->assertContains('issues.add', Role::cached($role)['permissions']);
    }
}
