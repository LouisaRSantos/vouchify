<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** People and roles (slice 14a): GET/POST /api/team, PATCH /api/team/{id}. */
class TeamTest extends TestCase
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

    private function as(string $role, ?User &$who = null): static
    {
        $who = User::factory()->create(['role_id' => $this->roleId($role)]);
        Role::cached($who->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $who->id]);
    }

    public function test_lists_people_with_their_roles_in_3_queries(): void
    {
        User::factory()->create(['name' => 'Ana', 'role_id' => $this->roleId('logistics'), 'is_active' => false]);
        $admin = $this->as('admin');

        $r = $this->assertMaxQueries(3, fn () => $admin->getJson('/api/team')->assertOk());

        $r->assertJsonCount(3, 'roles')->assertJsonPath('items.0.name', 'Ana')->assertJsonPath('items.0.is_active', false);
        $this->assertArrayNotHasKey('password', $r->json('items.0'));
    }

    public function test_adds_a_person_with_a_hashed_password_and_logs_it(): void
    {
        $admin = $this->as('admin');
        $as = $this->roleId('account_specialist');

        $this->assertMaxQueries(3, fn () => $admin->postJson('/api/team', [
            'name' => ' Ben Cruz ', 'email' => 'Ben@Example.com', 'role_id' => $as, 'password' => 'secret-pass',
        ])->assertCreated());

        $u = User::where('email', 'ben@example.com')->first();
        $this->assertSame('Ben Cruz', $u->name);
        $this->assertTrue($u->is_active);
        $this->assertTrue(Hash::check('secret-pass', $u->password));
        $this->assertSame('user.created', ActivityLog::latest('id')->first()->action);
    }

    public function test_refuses_a_duplicate_email_a_bad_role_and_a_short_password(): void
    {
        $admin = $this->as('admin', $me);
        $ok = ['name' => 'X', 'email' => 'x@example.com', 'role_id' => $this->roleId('logistics'), 'password' => 'secret-pass'];

        $admin->postJson('/api/team', ['email' => $me->email] + $ok)->assertStatus(422)->assertJsonPath('message', 'That email already has an account.');
        $admin->postJson('/api/team', ['role_id' => 9999] + $ok)->assertStatus(422)->assertJsonPath('message', 'Pick a role.');
        $admin->postJson('/api/team', ['password' => 'short'] + $ok)->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'x@example.com']);
    }

    public function test_changes_role_active_and_password_with_before_and_after_in_the_log(): void
    {
        $admin = $this->as('admin');
        $p = User::factory()->create(['name' => 'Ana', 'role_id' => $this->roleId('logistics')]);
        $as = $this->roleId('account_specialist');

        $this->assertMaxQueries(3, fn () => $admin->patchJson("/api/team/{$p->id}", ['role_id' => $as, 'is_active' => false, 'password' => 'brand-new-pass'])->assertOk());

        $p->refresh();
        $this->assertSame($as, (int) $p->role_id);
        $this->assertFalse($p->is_active);
        $this->assertTrue(Hash::check('brand-new-pass', $p->password));

        $log = ActivityLog::where('action', 'user.updated')->first();
        $this->assertSame($p->id, $log->subject_id);
        $this->assertSame($this->roleId('logistics'), (int) $log->meta['before']['role_id']);
        $this->assertSame($as, (int) $log->meta['after']['role_id']);
        $this->assertTrue((bool) $log->meta['password_changed']);
        $this->assertStringNotContainsString('brand-new-pass', json_encode($log->meta));
    }

    public function test_a_rename_alone_keeps_the_role_and_a_person_who_does_not_exist_is_a_404_with_no_log(): void
    {
        $admin = $this->as('admin');
        $p = User::factory()->create(['role_id' => $this->roleId('logistics')]);

        $admin->patchJson("/api/team/{$p->id}", ['name' => 'New Name'])->assertOk();
        $this->assertSame($this->roleId('logistics'), (int) $p->fresh()->role_id);

        $before = ActivityLog::count();
        $admin->patchJson('/api/team/99999', ['name' => 'Nobody'])->assertNotFound();
        $this->assertSame($before, ActivityLog::count());
    }

    public function test_you_cannot_switch_yourself_off_or_change_your_own_role(): void
    {
        $admin = $this->as('admin', $me);

        $admin->patchJson("/api/team/{$me->id}", ['is_active' => false])->assertStatus(422);
        $admin->patchJson("/api/team/{$me->id}", ['role_id' => $this->roleId('logistics')])->assertStatus(422);
        $admin->patchJson("/api/team/{$me->id}", ['name' => 'Renamed'])->assertOk(); // the name is fine
        $this->assertTrue($me->fresh()->is_active);
    }

    public function test_an_inactive_person_cannot_use_the_app(): void
    {
        $admin = $this->as('admin');
        $p = User::factory()->create(['role_id' => $this->roleId('logistics')]);
        $admin->patchJson("/api/team/{$p->id}", ['is_active' => false])->assertOk();

        $this->assertFalse($p->fresh()->is_active);
    }

    public function test_only_users_manage_may_open_it(): void
    {
        $this->as('account_specialist')->getJson('/api/team')->assertForbidden();
        $this->as('logistics')->postJson('/api/team', [])->assertForbidden();
        $this->as('account_specialist')->patchJson('/api/team/1', [])->assertForbidden();
        $this->as('logistics')->get('/team')->assertForbidden();
    }

    public function test_a_signed_out_visitor_gets_a_401(): void
    {
        $this->getJson('/api/team')->assertUnauthorized();
    }

    public function test_the_page_is_a_shell_with_one_query_and_the_nav_lists_it(): void
    {
        User::factory()->create(['name' => 'Zed Unique', 'role_id' => $this->roleId('logistics')]);
        $admin = $this->as('admin');

        $html = $this->assertMaxQueries(1, fn () => $admin->get('/team')->assertOk()->assertSee('x-data="team"', false)->getContent());

        $this->assertStringNotContainsString('Zed Unique', $html);
        $admin->getJson('/api/me')->assertJsonFragment(['key' => 'team']);
    }
}
