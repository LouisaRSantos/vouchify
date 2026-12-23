<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\IssueType;
use App\Models\Role;
use App\Models\User;
use App\Models\VoucherRequest;
use App\Support\CacheWarmer;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\ReturnReasonSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** A page never fills a cache (docs/optimization.md, Caches): CacheWarmer and the role writes keep them warm. */
class CacheWarmTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class, ReturnReasonSeeder::class]);
        Cache::flush();
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
    }

    private function as(User $user): static
    {
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function request(?User $as = null): VoucherRequest
    {
        $c = Customer::create(['email' => 'maria@example.com', 'name' => 'Maria Santos']);

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => 'RTV-1-1', 'customer_id' => $c->id, 'dr_no' => 'DR1', 'customer_dr' => 'DR1', 'shopify_order_name' => 'CRS1',
            'dr_date' => '2026-12-18', 'issue_type_id' => IssueType::where('code', 'wrong_sku_delivered')->value('id'), 'pcs_claimed' => 5,
            'source' => 'customer', 'stage' => 'filed', 'account_specialist_id' => $as?->id,
        ]));
    }

    public function test_after_a_cache_clear_the_warm_up_keeps_every_route_within_three_queries(): void
    {
        $admin = $this->user('admin');
        $as = $this->user('account_specialist');
        $logistics = $this->user('logistics');
        $r = $this->request($as);
        Cache::flush(); // what a deploy or `php artisan cache:clear` leaves

        CacheWarmer::run();

        $routes = [
            [$admin, ['/api/dashboard', '/api/requests', "/api/requests/{$r->id}", "/api/requests/{$r->id}/history", '/api/ras', '/api/requests/options',
                '/api/me', '/api/notifications', '/api/requests/reasons', '/api/requests/find', '/api/vouchers', '/api/settings', '/api/roles', '/api/users']],
            [$as, ['/api/requests', "/api/requests/{$r->id}", '/api/staff/home', '/api/me', '/api/notifications', '/api/requests/find']],
            [$logistics, ['/api/requests', '/api/staff/home', '/api/me', '/api/notifications']],
        ];
        foreach ($routes as [$user, $urls]) {
            foreach ($urls as $url) {
                $me = $this->as($user);
                $this->assertMaxQueries(3, fn () => $me->getJson($url)->assertOk());
            }
        }
    }

    public function test_the_warm_up_reads_only_what_is_missing(): void
    {
        $filled = $this->assertMaxQueries(7, fn () => CacheWarmer::run()); // all cold: role ids, roles, admin id, customer id, issue types, reasons, settings
        $this->assertSame(['4 roles', 'admin role id', 'customer role id', 'issue types', 'return reasons', 'settings'], $filled);

        $this->assertSame([], $this->assertMaxQueries(0, fn () => CacheWarmer::run()));

        IssueType::forgetCached();
        $this->assertSame(['issue types'], $this->assertMaxQueries(1, fn () => CacheWarmer::run()));
    }

    public function test_a_settings_cache_missing_a_new_key_is_rebuilt(): void
    {
        CacheWarmer::run();
        Cache::forever('settings:editable', ['auto_approve_limit' => '0.00']); // the cache an older deploy left behind

        $this->assertSame(['settings'], CacheWarmer::run());
        $this->assertArrayHasKey('orders_sync_minutes', Cache::get('settings:editable'));
    }

    public function test_the_command_says_what_it_filled(): void
    {
        $this->artisan('vouchify:warm-cache')->expectsOutputToContain('Filled: 4 roles')->assertSuccessful();
        $this->artisan('vouchify:warm-cache')->expectsOutput('Every cache was already warm.')->assertSuccessful();
    }

    /** What the query budget counted for the route itself (the deferred cache read runs after the response, outside it). */
    private function routeQueries($response): int
    {
        preg_match('/queries;desc="(\d+)"/', (string) $response->headers->get('Server-Timing'), $m);

        return (int) $m[1];
    }

    public function test_a_permission_change_leaves_the_role_cache_warm_and_right(): void
    {
        CacheWarmer::run();
        $logistics = Role::where('code', 'logistics')->value('id');
        $admin = $this->user('admin');

        $one = $this->as($admin)->putJson("/api/roles/{$logistics}/permissions/items.view", ['allowed' => true])->assertOk();
        $this->assertSame(3, $this->routeQueries($one));
        $this->assertContains('items.view', $this->assertMaxQueries(0, fn () => Role::cached($logistics))['permissions']);

        $bulk = $this->as($admin)->putJson("/api/roles/{$logistics}/permissions", ['allowed' => false, 'codes' => ['items.view']])->assertOk();
        $this->assertSame(3, $this->routeQueries($bulk));
        $this->assertNotContains('items.view', $this->assertMaxQueries(0, fn () => Role::cached($logistics))['permissions']);
    }

    public function test_a_rename_leaves_the_role_cache_warm_with_the_new_name(): void
    {
        CacheWarmer::run();
        $logistics = Role::where('code', 'logistics')->value('id');
        $admin = $this->user('admin');

        $res = $this->as($admin)->patchJson("/api/roles/{$logistics}", ['name' => 'Delivery checks'])->assertOk();

        $this->assertLessThanOrEqual(3, $this->routeQueries($res));
        $this->assertSame('Delivery checks', $this->assertMaxQueries(0, fn () => Role::cached($logistics))['name']);
    }

    public function test_a_new_role_is_warmed_by_the_next_run(): void
    {
        CacheWarmer::run();
        $id = $this->as($this->user('admin'))->postJson('/api/roles', ['name' => 'Auditor'])->assertCreated()->json('item.id');

        $this->assertSame(['1 roles'], CacheWarmer::run());
        $this->assertSame('Auditor', $this->assertMaxQueries(0, fn () => Role::cached($id))['name']);
    }
}
