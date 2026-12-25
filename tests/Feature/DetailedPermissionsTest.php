<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Support\PermissionRules;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\ReturnReasonSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Slice 18a: the `page.action` codes, the migration from the flat codes, and the routes that now check them. */
class DetailedPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_GRANTS = [
        'admin' => null, // every old code
        'account_specialist' => ['requests.file', 'requests.verify', 'requests.approve', 'requests.view_own', 'vouchers.view', 'ra.manage'],
        'logistics' => ['requests.approve', 'requests.view_all', 'vouchers.view'],
    ];

    private const OLD_CODES = ['requests.file', 'requests.verify', 'requests.approve', 'requests.view_all', 'requests.view_own', 'requests.close',
        'vouchers.view', 'ra.manage', 'customers.manage', 'reference.manage', 'users.manage', 'settings.manage', 'logs.view'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class, ReturnReasonSeeder::class]);
    }

    /** @return list<string> */
    private function grants(string $role): array
    {
        return Role::where('code', $role)->firstOrFail()->permissions()->orderBy('code')->pluck('code')->all();
    }

    /** A person whose role holds exactly these codes, signed in with the cache warm. */
    private function holding(string ...$codes): static
    {
        $role = Role::create(['code' => 'r'.uniqid(), 'name' => 'Custom '.uniqid(), 'is_system' => false]);
        $role->permissions()->attach(DB::table('permissions')->whereIn('code', $codes)->pluck('id'));
        $user = User::factory()->create(['role_id' => $role->id]);
        Role::cached($role->id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    /** The install as slice 17 left it: the flat codes and the grants the old seeder gave each role. */
    private function oldInstall(): void
    {
        DB::table('role_permissions')->delete();
        DB::table('permissions')->delete();
        foreach (self::OLD_CODES as $code) {
            DB::table('permissions')->insert(['code' => $code, 'name' => $code, 'group' => 'Work']);
        }
        $ids = DB::table('permissions')->pluck('id', 'code');
        foreach (self::OLD_GRANTS as $role => $codes) {
            $roleId = Role::where('code', $role)->value('id');
            foreach ($codes ?? self::OLD_CODES as $code) {
                DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $ids[$code]]);
            }
        }
    }

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_22_000004_detailed_permissions.php'))->up();
    }

    public function test_the_migration_gives_each_role_the_new_codes_of_the_old_ones_it_held_and_removes_the_old_codes(): void
    {
        $this->oldInstall();

        $this->migrate();
        $this->migrate(); // safe twice

        // vouchers.resend (18b) and items.view, items.sync (19a, 19c) have their own migrations, not this one
        $codes = array_values(array_diff(array_keys(RoleAndPermissionSeeder::PERMISSIONS), ['vouchers.resend', 'vouchers.check', 'items.view', 'items.sync', 'settings.run', 'roles.add', 'api.view']));
        $this->assertEqualsCanonicalizing($codes, $this->grants('admin'));
        $this->assertSame(
            ['ras.edit', 'ras.view', 'requests.add', 'requests.approve', 'requests.edit', 'requests.endorse', 'requests.view', 'vouchers.view'],
            $this->grants('account_specialist'),
        );
        $this->assertSame(['requests.approve', 'requests.every', 'requests.view', 'vouchers.view'], $this->grants('logistics'));
        $this->assertEqualsCanonicalizing($codes, DB::table('permissions')->pluck('code')->all(), 'no old code is left');
    }

    public function test_the_seeder_defaults_equal_what_the_migration_gives_an_old_install(): void
    {
        $fresh = ['account_specialist' => $this->grants('account_specialist'), 'logistics' => $this->grants('logistics'), 'admin' => $this->grants('admin')];

        $this->oldInstall();
        $this->migrate();

        foreach ($fresh as $role => $codes) {
            $this->assertEqualsCanonicalizing(array_values(array_diff($codes, ['vouchers.resend', 'vouchers.check', 'items.view', 'items.sync', 'settings.run', 'roles.add', 'api.view'])), $this->grants($role), $role);
        }
    }

    public function test_a_role_that_held_nothing_gains_nothing(): void
    {
        $this->oldInstall();
        $role = Role::create(['code' => 'viewer', 'name' => 'Viewer', 'is_system' => false]);

        $this->migrate();

        $this->assertSame([], $role->permissions()->pluck('code')->all());
    }

    public function test_a_fresh_install_without_roles_only_clears_the_old_codes(): void
    {
        DB::table('role_permissions')->delete();
        DB::table('roles')->delete();
        DB::table('permissions')->delete();
        DB::table('permissions')->insert(['code' => 'settings.manage', 'name' => 'x', 'group' => 'System']);

        $this->migrate();

        $this->assertSame(0, DB::table('permissions')->count());
    }

    public function test_the_page_rules_are_plain_strings(): void
    {
        $this->assertSame(['customers.edit', 'customers.view'], PermissionRules::toGrant('customers.edit'));
        $this->assertSame(['customers.view'], PermissionRules::toGrant('customers.view'));
        $this->assertTrue(PermissionRules::revokesPage('customers.view'));
        $this->assertFalse(PermissionRules::revokesPage('requests.endorse'));
        $this->assertSame('requests', PermissionRules::page('requests.endorse'));
        $this->assertContains('settings.edit', PermissionRules::locked(true));
        $this->assertNotContains('settings.edit', PermissionRules::locked(false));
    }

    public function test_every_code_is_page_dot_action_and_there_is_no_delete(): void
    {
        foreach (array_keys(RoleAndPermissionSeeder::PERMISSIONS) as $code) {
            $this->assertMatchesRegularExpression('/^[a-z]+\.[a-z]+$/', $code);
            $this->assertStringNotContainsString('delete', $code);
        }
    }

    public function test_customers_view_reads_and_customers_edit_changes(): void
    {
        $viewer = $this->holding('customers.view');
        $viewer->get('/customers')->assertOk();
        $viewer->getJson('/api/customers')->assertOk();
        $viewer->postJson('/api/customers/1/codes', ['code' => 'X1'])->assertForbidden();
        $viewer->deleteJson('/api/customers/1/codes/1')->assertForbidden();

        $this->holding('requests.view')->getJson('/api/customers')->assertForbidden();
    }

    public function test_users_view_lists_add_and_edit_are_separate_and_roles_have_their_own_pair(): void
    {
        $viewer = $this->holding('users.view');
        $viewer->get('/users')->assertOk();
        $viewer->getJson('/api/users')->assertOk()->assertJsonPath('can', ['add' => false, 'edit' => false]);
        $viewer->postJson('/api/users', [])->assertForbidden();
        $viewer->patchJson('/api/users/1', [])->assertForbidden();
        $viewer->get('/roles')->assertForbidden(); // the roles page needs roles.view
        $viewer->getJson('/api/roles')->assertForbidden();

        $this->holding('users.view', 'users.add')->postJson('/api/users', [])->assertStatus(422); // allowed in, then validated
        $this->holding('users.view', 'users.edit')->patchJson('/api/users/9999', ['name' => 'X'])->assertNotFound();
        $this->holding('roles.view')->get('/roles')->assertOk();
        $this->holding('roles.view')->getJson('/api/roles')->assertOk();
        $this->holding('roles.view')->putJson('/api/roles/1/permissions/logs.view', ['allowed' => true])->assertForbidden();
    }

    public function test_settings_view_reads_and_settings_edit_writes(): void
    {
        $viewer = $this->holding('settings.view');
        $viewer->get('/settings')->assertOk();
        $viewer->getJson('/api/settings')->assertOk();
        $viewer->putJson('/api/settings/auto_approve_limit', ['value' => '100.00'])->assertForbidden();

        $this->holding('settings.edit')->putJson('/api/settings/auto_approve_limit', ['value' => '100.00'])->assertOk();
    }

    public function test_each_reference_list_has_its_own_view_add_and_edit(): void
    {
        $issues = $this->holding('issues.view');
        $issues->get('/issues')->assertOk();
        $issues->getJson('/api/issue-types')->assertOk();
        $issues->postJson('/api/issue-types', ['name' => 'Cracked'])->assertForbidden();
        $issues->patchJson('/api/issue-types/1', ['is_active' => false])->assertForbidden();
        $issues->getJson('/api/return-reasons')->assertForbidden();
        $issues->get('/reasons')->assertForbidden();

        $this->holding('issues.view', 'issues.add')->postJson('/api/issue-types', ['name' => 'Cracked'])->assertCreated();
        $this->holding('reasons.view')->getJson('/api/return-reasons')->assertOk();
        $this->holding('reasons.view')->getJson('/api/issue-types')->assertForbidden();
    }

    public function test_adding_files_a_request_and_editing_fixes_a_returned_one(): void
    {
        $adder = $this->holding('requests.view', 'requests.add');
        $adder->get('/requests/new')->assertOk();
        $adder->getJson('/api/requests/options')->assertOk();
        $adder->get('/requests/1/fix')->assertForbidden();

        $editor = $this->holding('requests.view', 'requests.edit');
        $editor->get('/requests/1/fix')->assertOk();
        $editor->getJson('/api/requests/options')->assertOk(); // the fix form loads the same options
        $editor->get('/requests/new')->assertForbidden();
        $editor->postJson('/api/requests', [])->assertForbidden();

        $this->holding('requests.view')->getJson('/api/requests/options')->assertForbidden();
    }

    public function test_the_dashboard_follows_dashboard_view_and_the_nav_follows_the_view_codes(): void
    {
        $this->holding('requests.view')->getJson('/api/dashboard')->assertForbidden();

        $me = $this->holding('dashboard.view', 'requests.view', 'customers.view', 'ras.view', 'logs.view')->getJson('/api/me')->assertOk();
        $this->assertSame('Dashboard', collect($me->json('pages'))->firstWhere('key', 'home')['label']);
        $this->assertContains('requests', $me->json('pages.*.key'));
        $this->assertContains('customers', $me->json('pages.*.key'));
        $this->assertNotContains('settings', $me->json('pages.*.key'));
        $this->assertNotContains('roles', $me->json('pages.*.key'));
        $this->assertTrue($me->json('find'));

        $plain = $this->holding('requests.view')->getJson('/api/me');
        $this->assertSame('Home', collect($plain->json('pages'))->firstWhere('key', 'home')['label']);
        $this->assertNotContains('file', $plain->json('pages.*.key'));
    }
}
