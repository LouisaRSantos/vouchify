<?php

namespace Tests\Feature;

use App\Jobs\RunJobNow;
use App\Jobs\TestConnection;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SyncRun;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Settings, Test and Run now (slice 20b): the two queueing routes and their jobs. Never reaches Shopify. */
class TestConnectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(SettingSeeder::class);
        config(['services.shopify' => ['shop' => 'test-shop', 'client_id' => 'id', 'client_secret' => 'secret', 'api_version' => '2026-10']]);
        Http::preventStrayRequests();
    }

    private function as(string $role): static
    {
        $who = User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
        Role::cached($who->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $who->id]);
    }

    public function test_only_admin_holds_settings_run_by_default(): void
    {
        $this->assertSame(['Admin'], Role::whereHas('permissions', fn ($q) => $q->where('code', 'settings.run'))->pluck('name')->all());
        $this->as('account_specialist')->postJson('/api/settings/connections/erp/test')->assertForbidden();
    }

    public function test_a_test_queues_the_job_costs_3_queries_and_logs_who_asked(): void
    {
        Queue::fake();
        $admin = $this->as('admin');
        $admin->getJson('/api/settings'); // warms the role and settings caches

        $this->assertMaxQueries(3, fn () => $admin->postJson('/api/settings/connections/shopify/test')->assertStatus(202)->assertJsonPath('queued', true));

        Queue::assertPushed(TestConnection::class, fn ($j) => $j->name === 'shopify');
        $this->assertSame(['connection' => 'shopify'], ActivityLog::where('action', 'settings.test_requested')->sole()->meta);
        $this->assertSame(0, SyncRun::count()); // the page ran nothing
    }

    public function test_a_second_click_within_a_minute_costs_one_query_and_queues_nothing(): void
    {
        Queue::fake();
        $admin = $this->as('admin');
        $admin->postJson('/api/settings/connections/erp/test')->assertStatus(202);

        $this->assertMaxQueries(1, fn () => $admin->postJson('/api/settings/connections/erp/test')->assertStatus(202)->assertJsonPath('queued', false));

        Queue::assertPushed(TestConnection::class, 1);
        $admin->postJson('/api/settings/connections/shopify/test')->assertJsonPath('queued', true); // another connection has its own lock
    }

    public function test_an_unknown_connection_is_a_404_and_queues_nothing(): void
    {
        Queue::fake();

        $this->as('admin')->postJson('/api/settings/connections/sheets/test')->assertNotFound();

        Queue::assertNothingPushed();
    }

    public function test_the_job_records_shopify_ok_and_a_failure_without_leaking_it(): void
    {
        $down = false;
        $isDown = function () use (&$down) {
            return $down;
        };
        Http::fake(fn (Request $r) => match (true) { // `$down` is read by reference below
            $isDown() => Http::response([], 500),
            str_contains($r->url(), 'oauth/access_token') => Http::response(['access_token' => 'tok']),
            default => Http::response(['data' => ['shop' => ['name' => 'BF Egg'], 'currentAppInstallation' => ['accessScopes' => [['handle' => 'read_orders'], ['handle' => 'read_all_orders']]]]]),
        });

        TestConnection::dispatchSync('shopify');
        $ok = SyncRun::where('type', 'test_shopify')->sole();
        $this->assertSame(['done', ['scopes' => ['read_orders', 'read_all_orders']]], [$ok->status, $ok->counts]); // the live scopes (slice 34h)
        $this->as('admin')->getJson('/api/settings')->assertJsonPath('connections.shopify.scopes', ['read_orders', 'read_all_orders'])->assertJsonPath('connections.shopify.all_orders', true);
        Http::assertSent(fn (Request $r) => ! str_contains($r->url(), 'graphql') || $r->body() !== '' && str_contains($r->body(), '"variables":{}')); // {} not []: Shopify refuses []

        $down = true;
        TestConnection::dispatchSync('shopify');
        $failed = SyncRun::where('type', 'test_shopify')->latest('id')->first();
        $this->assertSame('failed', $failed->status);
        $this->assertNotNull($failed->finished_at);

        $viewer = $this->as('admin')->getJson('/api/settings');
        $viewer->assertJsonPath('connections.shopify.last.status', 'failed');
        $this->assertStringNotContainsString($failed->error, $viewer->getContent());
    }

    public function test_the_job_records_the_erp_read(): void
    {
        TestConnection::dispatchSync('erp'); // the sandbox ERP connection answers select 1

        $this->assertSame('done', SyncRun::where('type', 'test_erp')->sole()->status);
    }

    public function test_the_newest_sign_wins_on_the_connection_chip_and_run_is_in_the_json(): void
    {
        $admin = $this->as('admin');
        SyncRun::create(['type' => 'erp_check', 'status' => 'done', 'started_at' => now()->subHour(), 'finished_at' => now()->subHour()]);
        SyncRun::create(['type' => 'test_erp', 'status' => 'failed', 'started_at' => now()->subMinute(), 'finished_at' => now()]);

        $r = $admin->getJson('/api/settings');
        $r->assertJsonPath('connections.erp.last.status', 'failed')->assertJsonPath('can.run', true);
        $this->assertArrayNotHasKey('test_erp', collect($r->json('jobs'))->keyBy('key')->all()); // tests are not jobs in the table

        Role::where('code', 'logistics')->first()->permissions()->attach(Permission::where('code', 'settings.view')->value('id'));
        Cache::flush();
        $this->as('logistics')->getJson('/api/settings')->assertJsonPath('can.run', false);
    }

    public function test_run_now_queues_each_job_costs_3_queries_and_logs_who_asked(): void
    {
        Queue::fake();
        $admin = $this->as('admin');
        $admin->getJson('/api/settings'); // warms the role and settings caches

        foreach (['usage', 'customers', 'items', 'sheet', 'orders', 'drs'] as $key) {
            if ($key === 'sheet') {
                $admin->putJson('/api/settings/sheet_sync_on', ['value' => true])->assertOk();
            }
            $this->assertMaxQueries(3, fn () => $admin->postJson("/api/settings/jobs/{$key}/run")->assertStatus(202)->assertJsonPath('queued', true));
            Queue::assertPushed(RunJobNow::class, fn ($j) => $j->key === $key);
        }

        $this->assertSame(['usage', 'customers', 'items', 'sheet', 'orders', 'drs'], ActivityLog::where('action', 'settings.job_requested')->orderBy('id')->get()->map(fn ($l) => $l->meta['job'])->all());
        $this->assertSame(0, SyncRun::count()); // the page ran nothing
    }

    public function test_run_now_has_a_lock_a_404_and_a_permission(): void
    {
        Queue::fake();
        $admin = $this->as('admin');
        $admin->postJson('/api/settings/jobs/items/run')->assertStatus(202);

        $this->assertMaxQueries(1, fn () => $admin->postJson('/api/settings/jobs/items/run')->assertStatus(202)->assertJsonPath('queued', false));
        $admin->postJson('/api/settings/jobs/usage/run')->assertJsonPath('queued', true); // each job has its own lock
        Queue::assertPushed(RunJobNow::class, 2);

        foreach (['voucher', 'check_dr', 'email', 'cover', 'nope'] as $key) { // jobs with no button, and a made-up one
            $admin->postJson("/api/settings/jobs/{$key}/run")->assertNotFound();
        }
        $this->as('account_specialist')->postJson('/api/settings/jobs/usage/run')->assertForbidden();
        Queue::assertPushed(RunJobNow::class, 2);
    }

    public function test_the_order_sync_is_refused_while_off(): void
    {
        Queue::fake();
        $admin = $this->as('admin');
        $admin->postJson('/api/settings/jobs/orders/run')->assertStatus(409)->assertJsonPath('reload', true); // cold: no 4th query
        $admin->getJson('/api/settings');
        $admin->putJson('/api/settings/orders_sync_on', ['value' => false])->assertOk();

        $admin->postJson('/api/settings/jobs/orders/run')->assertStatus(422)->assertJsonPath('message', 'Turn the order sync on first.');

        Queue::assertNothingPushed();
    }

    public function test_the_delivery_check_is_refused_while_off(): void
    {
        Queue::fake();
        $admin = $this->as('admin');
        $admin->getJson('/api/settings');
        $admin->putJson('/api/settings/drs_sync_on', ['value' => false])->assertOk();

        $admin->postJson('/api/settings/jobs/drs/run')->assertStatus(422)->assertJsonPath('message', 'Turn the delivery check on first.');

        Queue::assertNothingPushed();
    }

    public function test_the_bos_api_test_asks_for_one_order_and_the_card_follows_it_without_the_key(): void
    {
        config(['services.azure_ra' => ['url' => 'https://ra.example.test/Get', 'key' => 'test-key']]);
        Http::fake(['ra.example.test/*' => Http::response([])]);

        TestConnection::dispatchSync('bos_api');

        $this->assertSame('done', SyncRun::where('type', 'test_bos_api')->sole()->status);
        Http::assertSent(fn ($r) => str_contains(urldecode($r->url()), "po_no eq 'CRS0'") && $r->hasHeader('Ocp-Apim-Subscription-Key', 'test-key'));
        $r = $this->as('admin')->getJson('/api/settings');
        $r->assertJsonPath('connections.bos_api.last.status', 'done')->assertJsonPath('connections.bos_api.set', true);
        $this->assertStringNotContainsString('test-key', $r->getContent());

        config(['services.azure_ra.key' => null]);
        $this->as('admin')->getJson('/api/settings')->assertJsonPath('connections.bos_api.set', false);
    }

    public function test_run_now_on_the_order_sync_skips_the_wait_between_runs(): void
    {
        config(['services.shopify' => ['shop' => 'test-shop', 'client_id' => 'id', 'client_secret' => 'secret', 'api_version' => '2026-10']]);
        Http::preventStrayRequests();
        Http::fake(['*/oauth/access_token' => Http::response(['access_token' => 'tok']),
            '*/graphql.json' => Http::response(['data' => ['orders' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]]])]);
        SyncRun::create(['type' => 'shopify_orders', 'status' => 'done', 'started_at' => now()->subMinutes(5), 'finished_at' => now()]);

        (new RunJobNow('orders'))->handle(); // 5 minutes after the last run: the scheduler would wait, a person does not

        $this->assertSame(2, SyncRun::where('type', 'shopify_orders')->count());
    }

    public function test_the_sheet_copy_is_refused_while_off_and_on_a_cold_cache(): void
    {
        Queue::fake();
        $admin = $this->as('admin');

        $admin->postJson('/api/settings/jobs/sheet/run')->assertStatus(409)->assertJsonPath('reload', true); // cold: no 4th query
        $admin->getJson('/api/settings');
        $admin->postJson('/api/settings/jobs/sheet/run')->assertStatus(422);

        Queue::assertNothingPushed();
        $this->assertSame(0, ActivityLog::where('action', 'settings.job_requested')->count());
    }

    public function test_the_jobs_json_says_which_ones_have_a_button(): void
    {
        $jobs = collect($this->as('admin')->getJson('/api/settings')->json('jobs'))->pluck('runnable', 'key')->all();

        $this->assertSame(['check_dr' => false, 'voucher' => false, 'email' => false, 'cover' => false, 'usage' => true, 'customers' => true, 'items' => true, 'sheet' => true, 'orders' => true, 'drs' => true], $jobs);
    }

    public function test_the_job_runs_the_real_one_and_it_records_its_own_run(): void
    {
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'oauth/access_token')) {
                return Http::response(['access_token' => 'tok']);
            }

            return Http::response(['data' => ['customers' => ['nodes' => [[
                'id' => 'gid://shopify/Customer/55', 'email' => 'ana@shop.ph', 'firstName' => 'Ana', 'lastName' => 'Cruz', 'updatedAt' => '2026-12-01T00:00:00Z', 'defaultAddress' => null,
            ]], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => 'c1']]]]);
        });

        RunJobNow::dispatchSync('customers');

        $this->assertSame('ana@shop.ph', Customer::sole()->email);
        $this->assertSame('done', SyncRun::where('type', 'shopify_customers')->sole()->status);
    }
}
