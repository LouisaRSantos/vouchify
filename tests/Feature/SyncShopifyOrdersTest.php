<?php

namespace Tests\Feature;

use App\Jobs\SyncShopifyOrders;
use App\Models\Setting;
use App\Models\SyncRun;
use App\Support\SettingRules;
use App\Support\Shopify;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Slice 34a. Tests never reach Shopify: every call is faked, and a stray call fails the test (docs/shopify.md). */
class SyncShopifyOrdersTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{query: string, variables: array<string, mixed>}> every orders call */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shopify' => ['shop' => 'test-shop', 'client_id' => 'id', 'client_secret' => 'secret', 'api_version' => '2026-10']]);
        Http::preventStrayRequests();
        // the 34a tests are about the changes pass: the history fill is finished here (its own tests below set it up)
        Setting::create(['key' => 'shopify_orders_backfill', 'value' => ['want' => '3', 'before' => null, 'done' => true]]);
    }

    private function node(string $id, string $name = 'CRS45524', ?string $customer = '9929405431999', string $updated = '2026-12-23T05:10:53Z', array $extra = []): array
    {
        return [
            'id' => "gid://shopify/Order/{$id}", 'name' => $name, 'createdAt' => '2026-12-22T12:22:29Z', 'updatedAt' => $updated, 'cancelledAt' => null,
            'displayFinancialStatus' => 'PAID', 'displayFulfillmentStatus' => 'UNFULFILLED',
            'customer' => $customer ? ['id' => "gid://shopify/Customer/{$customer}"] : null,
            'currentSubtotalPriceSet' => ['shopMoney' => ['amount' => '18664.0']], 'currentTotalDiscountsSet' => ['shopMoney' => ['amount' => '0.0']],
            'currentTotalPriceSet' => ['shopMoney' => ['amount' => '18664.0']],
            'lineItems' => ['nodes' => [['title' => 'Premium Eggs - Large 12s (Luzon)', 'sku' => 'LBF', 'quantity' => 100, 'originalUnitPriceSet' => ['shopMoney' => ['amount' => '135.5']]]]],
            'fulfillments' => [],
            ...$extra,
        ];
    }

    /**
     * @param  list<list<array<string, mixed>>>  $pages  one list of orders per call
     * @param  bool  $chained  every page but the last has a next page; false: each call is a whole run of one page
     */
    private function fakeShopify(array $pages, int $status = 200, bool $chained = true): void
    {
        $i = 0;
        Http::fake(function (Request $req) use ($pages, $status, $chained, &$i) {
            if (str_contains($req->url(), 'oauth/access_token')) {
                return Http::response(['access_token' => 'tok']);
            }
            $this->calls[] = ['query' => $req->data()['query'], 'variables' => $req->data()['variables']];
            if ($status !== 200) {
                return Http::response([], $status);
            }
            $nodes = $pages[min($i, count($pages) - 1)];
            $more = $chained && $i < count($pages) - 1;
            $i++;

            return Http::response(['data' => ['orders' => ['nodes' => $nodes, 'pageInfo' => ['hasNextPage' => $more, 'endCursor' => "c{$i}"]]]]);
        });
    }

    private function sync(): void
    {
        app(SyncShopifyOrders::class)->handle(app(Shopify::class));
    }

    public function test_copies_an_order_with_ids_as_text_money_as_decimals_and_manila_times(): void
    {
        $this->fakeShopify([[$this->node('6123456789012')]]);

        $this->sync();

        $o = DB::table('orders')->sole();
        $this->assertSame(['6123456789012', 'CRS45524', '9929405431999'], [$o->shopify_order_id, $o->name, $o->shopify_customer_id]);
        $this->assertSame(['18664.00', '0.00', '18664.00'], array_map(fn ($v) => bcadd((string) $v, '0', 2), [$o->subtotal, $o->discounts, $o->total])); // SQLite drops the trailing zeros
        $this->assertSame('2026-12-22 20:22:29', (string) $o->placed_at); // 12:22 UTC is 8:22 PM in Manila
        $this->assertSame(['PAID', 'UNFULFILLED', null, null], [$o->financial_status, $o->fulfillment_status, $o->fulfilled_at, $o->cancelled_at]);
        $this->assertSame([['title' => 'Premium Eggs - Large 12s (Luzon)', 'sku' => 'LBF', 'qty' => 100, 'price' => '135.50']], json_decode($o->items, true));
        $this->assertSame('2026-12-23T05:10:53Z', Setting::find('shopify_orders_since')->value);
        $this->assertSame(['status' => 'done', 'counts' => ['seen' => 1, 'older' => 0, 'pages' => 1]], SyncRun::sole()->only('status', 'counts'));
        $this->assertSame("updated_at:>='".now()->subDays(60)->utc()->toIso8601ZuluString()."'", $this->calls[0]['variables']['q']); // a first run starts 60 days back
    }

    public function test_a_second_run_updates_the_order_and_never_duplicates_it(): void
    {
        $this->fakeShopify([[$this->node('61')], [$this->node('61', updated: '2026-12-23T06:00:00Z', extra: [
            'displayFulfillmentStatus' => 'FULFILLED',
            'fulfillments' => [['createdAt' => '2026-12-23T05:30:00Z', 'status' => 'CANCELLED'], ['createdAt' => '2026-12-23T05:10:53Z', 'status' => 'SUCCESS']],
        ])]], chained: false);

        $this->sync();
        $this->travel(61)->minutes();
        $this->sync();

        $o = DB::table('orders')->sole();
        $this->assertSame(['FULFILLED', '2026-12-23 13:10:53'], [$o->fulfillment_status, (string) $o->fulfilled_at]); // only the successful one counts
        $this->assertSame("updated_at:>='2026-12-23T05:10:53Z'", $this->calls[1]['variables']['q']);
    }

    public function test_keeps_a_cancelled_order_and_a_guest_order(): void
    {
        $this->fakeShopify([[$this->node('71', 'CRS1', extra: ['cancelledAt' => '2026-12-23T01:00:00Z']), $this->node('72', 'CRS2', customer: null)]]);

        $this->sync();

        $this->assertSame('2026-12-23 09:00:00', (string) DB::table('orders')->where('name', 'CRS1')->value('cancelled_at'));
        $this->assertNull(DB::table('orders')->where('name', 'CRS2')->value('shopify_customer_id'));
    }

    public function test_follows_the_cursor_and_moves_the_watermark_after_each_page(): void
    {
        $this->fakeShopify([[$this->node('81', 'CRS1', updated: '2026-12-01T00:00:00Z')], [$this->node('82', 'CRS2', updated: '2026-12-02T00:00:00Z')]]);

        $this->sync();

        $this->assertSame(2, DB::table('orders')->count());
        $this->assertSame([null, 'c1'], array_column(array_column($this->calls, 'variables'), 'after'));
        $this->assertSame('2026-12-02T00:00:00Z', Setting::find('shopify_orders_since')->value);
        $this->assertSame(['seen' => 2, 'older' => 0, 'pages' => 2], SyncRun::sole()->counts);
    }

    public function test_a_failed_call_keeps_the_watermark_and_logs_the_failure(): void
    {
        Setting::create(['key' => 'shopify_orders_since', 'value' => '2026-12-01T00:00:00Z']);
        $this->fakeShopify([[]], 500);

        $this->sync();

        $this->assertSame('2026-12-01T00:00:00Z', Setting::find('shopify_orders_since')->value);
        $run = SyncRun::sole();
        $this->assertSame(['failed', 'Shopify answered HTTP 500.'], [$run->status, $run->error]);
        $this->assertFalse((bool) DB::table('api_logs')->where('call', 'Sync orders')->sole()->ok);
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_does_nothing_while_switched_off(): void
    {
        Setting::create(['key' => 'orders_sync_on', 'value' => false]);
        $this->fakeShopify([[$this->node('91')]]);

        $this->sync();

        $this->assertSame([], $this->calls);
        $this->assertSame(0, SyncRun::count());
    }

    public function test_waits_the_set_minutes_between_runs(): void
    {
        Setting::create(['key' => 'orders_sync_minutes', 'value' => 60]);
        $this->fakeShopify([[$this->node('95')]]);

        $this->sync();
        $this->travel(30)->minutes();
        $this->sync(); // too soon: no call
        $this->assertCount(1, $this->calls);

        $this->travel(30)->minutes(); // 60 minutes after the first run, on the scheduler's quarter hour
        $this->sync();
        $this->assertCount(2, $this->calls);
        $this->assertSame(2, SyncRun::count());

        (new SyncShopifyOrders(force: true))->handle(app(Shopify::class)); // by hand: no wait
        $this->assertCount(3, $this->calls);
    }

    public function test_a_forced_run_still_obeys_the_off_switch(): void
    {
        Setting::create(['key' => 'orders_sync_on', 'value' => false]);
        $this->fakeShopify([[$this->node('97')]]);

        (new SyncShopifyOrders(force: true))->handle(app(Shopify::class));

        $this->assertSame([], $this->calls);
    }

    public function test_only_reads_shopify(): void
    {
        $this->fakeShopify([[$this->node('99')]]);

        $this->sync();

        $this->assertStringNotContainsString('mutation', $this->calls[0]['query']);
    }

    // ---------- the history fill (slice 34h) ----------

    /**
     * Changes pass: one empty page. Fill pass: $older(n) gives the nth older page as [nodes, hasNext].
     *
     * @param  callable(int): array{0: list<array<string, mixed>>, 1: bool}  $older
     */
    private function fakeFill(callable $older): void
    {
        Setting::where('key', 'shopify_orders_backfill')->delete(); // not filled yet
        $n = 0;
        Http::fake(function (Request $req) use ($older, &$n) {
            if (str_contains($req->url(), 'oauth/access_token')) {
                return Http::response(['access_token' => 'tok']);
            }
            $this->calls[] = ['query' => $req->data()['query'], 'variables' => $req->data()['variables']];
            if (str_contains($req->data()['query'], 'sortKey: UPDATED_AT')) {
                return Http::response(['data' => ['orders' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]]]);
            }
            [$nodes, $more] = $older(++$n);

            return Http::response(['data' => ['orders' => ['nodes' => $nodes, 'pageInfo' => ['hasNextPage' => $more, 'endCursor' => "o{$n}"]]]]);
        });
    }

    private function old(string $id, string $created): array
    {
        return $this->node($id, "CRS{$id}", extra: ['createdAt' => $created]);
    }

    /** @return list<array{query: string, variables: array<string, mixed>}> the fill's calls */
    private function fillCalls(): array
    {
        return array_values(array_filter($this->calls, fn ($c) => str_contains($c['query'], 'sortKey: CREATED_AT')));
    }

    public function test_the_fill_copies_older_orders_newest_first_back_to_the_set_months_then_stops(): void
    {
        $this->freezeSecond(); // the expected date is worked out after the run
        $this->fakeFill(fn ($n) => [[$this->old("10{$n}", "2026-1{$n}-01T00:00:00Z")], $n < 2]);

        $this->sync();

        $this->assertSame(2, DB::table('orders')->count());
        $fill = $this->fillCalls();
        $this->assertCount(2, $fill);
        $this->assertSame(["created_at:>='".now()->subMonthsNoOverflow(3)->utc()->toIso8601ZuluString()."'", true, null], [$fill[0]['variables']['q'], $fill[0]['variables']['reverse'], $fill[0]['variables']['after']]);
        $this->assertSame('o1', $fill[1]['variables']['after']); // one query, followed by its cursor
        $this->assertSame(['want' => '3', 'before' => '2026-12-01T00:00:00Z', 'done' => true], Setting::find('shopify_orders_backfill')->value);
        $this->assertSame(['seen' => 0, 'older' => 2, 'pages' => 3], SyncRun::sole()->counts);
        $this->assertStringNotContainsString('mutation', $fill[0]['query']); // read only

        $this->travel(61)->minutes();
        $this->sync(); // done: no more fill calls
        $this->assertCount(2, $this->fillCalls());
    }

    public function test_a_capped_run_resumes_from_the_oldest_order_it_saved_and_catches_up_every_15_minutes(): void
    {
        Setting::create(['key' => 'orders_sync_minutes', 'value' => 60]);
        $this->fakeFill(fn ($n) => [[$this->old("20{$n}", sprintf('2026-11-%02dT00:00:00Z', 30 - $n))], true]); // more every time

        $this->sync();

        $this->assertCount(SyncShopifyOrders::PAGES - 1, $this->fillCalls()); // the changes pass took one page
        $this->assertSame(['want' => '3', 'before' => '2026-11-11T00:00:00Z', 'done' => false], Setting::find('shopify_orders_backfill')->value);

        $this->travel(15)->minutes(); // unfinished: the 15-minute beat, not the hour
        $this->sync();
        $next = $this->fillCalls()[SyncShopifyOrders::PAGES - 1];
        $this->assertNull($next['variables']['after']);
        $this->assertStringStartsWith("created_at:<='2026-11-11T00:00:00Z' AND created_at:>=", $next['variables']['q']);
        $this->assertSame(2, SyncRun::count());
    }

    public function test_changing_the_reach_starts_the_fill_again_and_every_order_has_no_lower_bound(): void
    {
        $this->fakeFill(fn ($n) => [[], false]);
        Setting::create(['key' => 'shopify_orders_backfill', 'value' => ['want' => '3', 'before' => '2026-09-23T00:00:00Z', 'done' => true]]);
        Setting::create(['key' => 'orders_history_months', 'value' => 6]);

        $this->sync();
        $this->assertSame("created_at:>='".now()->subMonthsNoOverflow(6)->utc()->toIso8601ZuluString()."'", $this->fillCalls()[0]['variables']['q']);
        $this->assertSame(['want' => '6', 'before' => null, 'done' => true], Setting::find('shopify_orders_backfill')->value); // nothing older: done

        Setting::create(['key' => 'orders_history_all', 'value' => true]);
        $this->travel(61)->minutes();
        $this->sync();
        $this->assertNull($this->fillCalls()[1]['variables']['q']); // every order
        $this->assertSame('all', Setting::find('shopify_orders_backfill')->value['want']);
    }

    public function test_the_fill_shares_the_page_cap_and_a_failure_keeps_its_place(): void
    {
        Setting::updateOrCreate(['key' => 'shopify_orders_backfill'], ['value' => ['want' => '3', 'before' => '2026-11-15T00:00:00Z', 'done' => false]]);
        $this->fakeShopify([[]], 500);

        $this->sync();

        $this->assertSame('failed', SyncRun::sole()->status);
        $this->assertSame(['want' => '3', 'before' => '2026-11-15T00:00:00Z', 'done' => false], Setting::find('shopify_orders_backfill')->value);
    }

    public function test_the_history_settings_take_2_to_36_months_or_every_order(): void
    {
        $this->assertSame([2, 36, null, null], array_map(fn ($v) => SettingRules::clean('orders_history_months', $v), ['2', '36', '1', '37']));
        $this->assertSame([true, false], [SettingRules::clean('orders_history_all', 'on'), SettingRules::clean('orders_history_all', 'off')]);
        $this->assertSame([3, false], [Setting::DEFAULTS['orders_history_months'], Setting::DEFAULTS['orders_history_all']]);
    }

    public function test_the_settings_accept_only_on_off_and_15_to_1440_minutes(): void
    {
        $this->assertSame([15, 1440, null, null], array_map(fn ($v) => SettingRules::clean('orders_sync_minutes', $v), ['15', '1440', '14', '1441']));
        $this->assertSame([true, false, null], array_map(fn ($v) => SettingRules::clean('orders_sync_on', $v), ['on', 'off', 'maybe']));
        $this->assertSame([true, 60], [Setting::DEFAULTS['orders_sync_on'], Setting::DEFAULTS['orders_sync_minutes']]);
    }
}
