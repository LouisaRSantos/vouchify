<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ShellTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function userWithRole(string $code): User
    {
        return User::factory()->create(['role_id' => Role::where('code', $code)->value('id')]);
    }

    /** Signed in the way a real browser is: a user id in the session, so auth costs its real query. */
    private function signedIn(User $user): static
    {
        // a new request gets a new guard: the test app would otherwise keep the previous user signed in
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    /** Pretend a screen has been built: register its route, as the slice that builds it will. */
    private function screen(string $uri, string $name): void
    {
        Route::middleware('auth')->get($uri, fn () => 'ok')->name($name);
        app('router')->getRoutes()->refreshNameLookups(); // routes added after boot are not found by name until this runs
    }

    private function warm(User $user): void
    {
        $user->hasPermission('anything');
    }

    // In-place navigation (slice 16): shell.js swaps <main> using these parts of every screen's page.
    public function test_every_shell_page_has_what_in_place_navigation_swaps(): void
    {
        $admin = $this->userWithRole('admin');
        $this->warm($admin);

        foreach (['/home', '/requests', '/vouchers', '/customers', '/issues', '/reasons', '/requests/new'] as $url) {
            $this->assertMaxQueries(1, fn () => $this->signedIn($admin)->get($url)
                ->assertOk()
                ->assertSee('<main id="main"', false)
                ->assertSee('id="app"', false)
                ->assertSee('data-k="', false)
                ->assertSee('<template id="page-sk">', false)
                ->assertSee('<title>', false));
        }
    }

    // ----- permission checks -----

    public function test_a_cold_permission_check_costs_one_query_and_a_warm_one_costs_none(): void
    {
        $user = $this->userWithRole('account_specialist');

        $this->assertMaxQueries(1, fn () => $user->hasPermission('vouchers.view'));

        $this->assertMaxQueries(0, function () use ($user) {
            $this->assertTrue($user->hasPermission('vouchers.view'));
            $this->assertTrue($user->hasPermission('requests.approve'));
            $this->assertFalse($user->hasPermission('users.edit'));
            $this->assertSame('Account Specialist', $user->roleName());
        });
    }

    public function test_gate_and_can_use_permission_codes_not_role_names(): void
    {
        $as = $this->userWithRole('account_specialist');
        $logistics = $this->userWithRole('logistics');
        $admin = $this->userWithRole('admin');
        $this->warm($as);
        $this->warm($logistics);
        $this->warm($admin);

        $this->assertMaxQueries(0, function () use ($as, $logistics, $admin) {
            $this->assertTrue($as->can('requests.endorse'));
            $this->assertFalse($logistics->can('requests.endorse'));
            $this->assertTrue($logistics->can('requests.approve'));
            $this->assertTrue($admin->can('users.edit'));
            $this->assertFalse($as->can('no.such.permission'));
            $this->assertTrue(Gate::forUser($admin)->allows('logs.view'));
        });
    }

    public function test_the_can_middleware_lets_the_right_role_through(): void
    {
        Route::middleware(['auth', 'can:users.edit'])->get('/t/admin-only', fn () => 'ok');
        $admin = $this->userWithRole('admin');
        $as = $this->userWithRole('account_specialist');

        $this->signedIn($admin)->get('/t/admin-only')->assertOk();
        $this->signedIn($as)->get('/t/admin-only')->assertForbidden();
    }

    public function test_a_changed_grant_shows_after_the_cache_is_forgotten_and_the_seeder_forgets_it(): void
    {
        $user = $this->userWithRole('logistics');
        $this->assertFalse($user->hasPermission('customers.edit'));

        $role = Role::where('code', 'logistics')->first();
        $role->permissions()->attach(Permission::where('code', 'customers.edit')->value('id'));
        $this->assertFalse($user->hasPermission('customers.edit'), 'still the cached copy');

        Role::forgetCache($role->id);
        $this->assertTrue($user->hasPermission('customers.edit'));

        // the seeder clears every role, so a re-seed never leaves a stale copy behind
        $role->permissions()->detach(Permission::where('code', 'customers.edit')->value('id'));
        $this->seed(RoleAndPermissionSeeder::class);
        $this->assertFalse($user->hasPermission('customers.edit'));
    }

    // ----- GET /api/me -----

    public function test_me_is_refused_for_guests_without_a_query(): void
    {
        $response = $this->assertMaxQueries(0, fn () => $this->getJson('/api/me'));

        $response->assertUnauthorized();
    }

    public function test_me_costs_one_query_when_the_role_cache_is_warm_and_two_when_cold(): void
    {
        $user = $this->userWithRole('admin');

        $this->assertMaxQueries(2, fn () => $this->signedIn($user)->getJson('/api/me'))->assertOk();
        $this->assertMaxQueries(1, fn () => $this->signedIn($user)->getJson('/api/me'))->assertOk();
    }

    public function test_me_lists_only_the_pages_that_are_built_and_allowed(): void
    {
        $as = $this->userWithRole('account_specialist');
        $logistics = $this->userWithRole('logistics');

        // Home, Requests, Vouchers, RA records and File a request are built, and the Account Specialist holds the permissions for them
        $this->signedIn($as)->getJson('/api/me')->assertOk()
            ->assertJsonPath('name', $as->name)
            ->assertJsonPath('email', $as->email)
            ->assertJsonPath('role', 'Account Specialist')
            ->assertJsonCount(5, 'pages')
            ->assertJsonPath('pages.0', ['key' => 'home', 'label' => 'Home', 'group' => 'Work', 'icon' => 'home', 'url' => '/home'])
            ->assertJsonPath('pages.4', ['key' => 'file', 'label' => 'File a request', 'group' => 'Work', 'icon' => 'file', 'url' => '/requests/new']);
        $this->assertSame(['home', 'requests', 'vouchers'], $this->signedIn($logistics)->getJson('/api/me')->json('pages.*.key'));

        // a screen appears in the nav as soon as its route exists, for the roles that hold its permission (every page is built now, so
        // this adds a pretend one)
        $admin = $this->userWithRole('admin');
        config(['pages.pages' => [...config('pages.pages'), ['key' => 'later', 'label' => 'Later', 'group' => 'System', 'permission' => 'logs.view', 'route' => 'later.index']]]);
        $this->assertNotContains('later', $this->signedIn($admin)->getJson('/api/me')->json('pages.*.key'));
        $this->screen('/later', 'later.index');

        $this->assertContains('later', $this->signedIn($admin)->getJson('/api/me')->json('pages.*.key'));
        $this->assertSame(['home', 'requests', 'vouchers', 'ras', 'file'], $this->signedIn($as)->getJson('/api/me')->json('pages.*.key'));
        $this->assertSame(['home', 'requests', 'vouchers'], $this->signedIn($logistics)->getJson('/api/me')->json('pages.*.key'));
    }

    public function test_an_admin_sees_a_dashboard_where_others_see_home(): void
    {
        $admin = $this->userWithRole('admin');

        $pages = $this->signedIn($admin)->getJson('/api/me')->json('pages');

        $this->assertSame(['key' => 'home', 'label' => 'Dashboard', 'group' => 'Work', 'icon' => 'dash', 'url' => '/home'], $pages[0]);
        $this->assertSame(['key' => 'users', 'label' => 'Users', 'group' => 'System', 'icon' => 'users', 'url' => '/users'], collect($pages)->firstWhere('key', 'users'));
        $this->assertSame(['key' => 'roles', 'label' => 'Roles', 'group' => 'System', 'icon' => 'roles', 'url' => '/roles'], collect($pages)->firstWhere('key', 'roles'));
    }

    public function test_the_find_egg_needs_a_built_request_list_and_the_permission(): void
    {
        $as = $this->userWithRole('account_specialist');
        $logistics = $this->userWithRole('logistics');

        // requests.view opens the list (the AS sees their own, Logistics every request); a role with neither is covered in RequestAccessTest
        $this->signedIn($as)->getJson('/api/me')->assertJsonPath('find', true)->assertJsonPath('counts.home', 0);
        $this->signedIn($logistics)->getJson('/api/me')->assertJsonPath('find', true);
    }

    public function test_every_page_in_the_registry_asks_for_a_real_permission_and_a_route_name(): void
    {
        $codes = Permission::pluck('code')->all();

        foreach (config('pages.pages') as $page) {
            foreach ((array) $page['permission'] as $code) {
                $this->assertContains($code, $codes, "{$page['key']} needs an unknown permission");
            }
            $this->assertNotEmpty($page['route']);
            $this->assertContains($page['group'], ['Work', 'Reference data', 'System']);
        }
        // the front end has an icon for each page it can be asked to draw
        $js = file_get_contents(resource_path('js/shell.js'));
        foreach (config('pages.pages') as $page) {
            $this->assertStringContainsString($page['key'].':', $js, "no icon for {$page['key']}");
        }
    }

    // ----- the shell page -----

    public function test_home_is_a_shell_with_no_data_in_it_and_one_query(): void
    {
        $user = $this->userWithRole('admin');
        $this->warm($user);

        $response = $this->assertMaxQueries(1, fn () => $this->signedIn($user)->get('/home'));

        $response->assertOk()
            ->assertSee('id="app"', false)
            ->assertSee('id="nav"', false)
            ->assertSee('id="bar"', false)
            ->assertSee('Log out')
            ->assertSee('Theme')
            ->assertSee('role="switch"', false)
            ->assertSee('vouchify-theme')
            ->assertDontSee($user->name)
            ->assertDontSee($user->email)
            ->assertDontSee($user->roleName());
    }

    public function test_signed_in_pages_and_the_nav_data_are_never_cached_by_the_browser(): void
    {
        $user = $this->userWithRole('admin');

        $this->signedIn($user)->get('/home')->assertHeader('Cache-Control', 'no-store, private');
        $this->signedIn($user)->getJson('/api/me')->assertHeader('Cache-Control', 'no-store, private');
        $this->signedIn($user)->post('/logout')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_a_guest_is_sent_from_the_shell_to_login_without_a_query(): void
    {
        $this->assertMaxQueries(0, fn () => $this->get('/home'))->assertRedirect('/login');
    }
}
