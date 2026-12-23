<?php

namespace Tests\Feature;

use App\Jobs\SyncOrderDrs;
use App\Models\Setting;
use App\Models\SyncRun;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The DRs behind each shipped order and their BOS dates (slice 34c, docs/rules.md, Orders). The API is always faked. */
class SyncOrderDrsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://ra.example.test/odata/RaMasterlistDbase/Get';

    private int $n = 0;

    /** @var array<string, list<string>> order name => DR numbers the fake API knows */
    private array $ra = [];

    /** the next this-many calls answer HTTP 500 */
    private int $errors = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.azure_ra' => ['url' => self::URL, 'key' => 'test-key']]);
        Schema::connection('erp')->create('net_delivered', function (Blueprint $t) {
            $t->id();
            $t->string('dr_no', 50);
            $t->string('dr_item_code', 50);
            $t->decimal('dr_unit_price', 18, 6)->nullable();
            $t->decimal('dr_net_qty', 18, 6)->nullable();
            $t->decimal('dr_ret_qty', 18, 6)->nullable();
            $t->date('dr_received_date')->nullable();
        });
        $this->travelTo('2026-12-23 12:00:00');

        // the fake API answers the CRS numbers in the $filter it is given, the way the real one does
        Http::fake(fn (Request $r) => $this->errors-- > 0 ? Http::response('', 500) : Http::response(collect($this->asked($r))->flatMap(fn ($po) => array_map(
            fn ($dr) => ['uuid' => 'x', 'pO_No' => $po, 'dR_Number' => $dr, 'invoice_Amount' => 1.0], $this->ra[$po] ?? [],
        ))->values()->all()));
    }

    /** @return list<string> the CRS numbers in the call's $filter */
    private function asked(Request $r): array
    {
        parse_str(parse_url($r->url(), PHP_URL_QUERY), $q);
        preg_match_all("/'([^']+)'/", $q['$filter'], $m);

        return $m[1];
    }

    private function order(string $name, array $over = []): void
    {
        DB::table('orders')->insert([
            'shopify_order_id' => (string) (7000 + ++$this->n), 'name' => $name, 'shopify_customer_id' => '9929405431999',
            'placed_at' => '2026-12-10 10:00:00', 'financial_status' => 'PAID', 'fulfillment_status' => 'FULFILLED', 'fulfilled_at' => '2026-12-15 10:00:00',
            'cancelled_at' => null, 'subtotal' => '1000.00', 'discounts' => '0.00', 'total' => '1000.00', 'items' => '[]',
            'shopify_updated_at' => '2026-12-15 10:00:00', 'synced_at' => now(), ...$over,
        ]);
    }

    /** One DR line in BOS: $qty at $price, received on $on. */
    private function dr(string $dr, string $on, string $price = '10', string $qty = '100', string $ret = '0'): void
    {
        DB::connection('erp')->table('net_delivered')->insert(['dr_no' => $dr, 'dr_item_code' => '14000084', 'dr_unit_price' => $price, 'dr_net_qty' => $qty, 'dr_ret_qty' => $ret, 'dr_received_date' => $on]);
    }

    private function row(string $name): object
    {
        return DB::table('orders')->where('name', $name)->first();
    }

    public function test_an_order_gets_its_drs_its_first_and_latest_dates_and_is_complete_once_the_value_adds_up(): void
    {
        $this->order('CRS1'); // ₱1,000 in two parts
        $this->order('CRS2', ['subtotal' => '3000.00']); // only ₱500 of ₱3,000 arrived so far
        $this->ra = ['CRS1' => ['DR-A', 'DR-B'], 'CRS2' => ['DR-C']];
        $this->dr('DR-A', '2026-12-17', '10', '40', '10'); // ₱500, returns count as delivered
        $this->dr('DR-B', '2026-12-19', '10', '50'); // ₱500
        $this->dr('DR-C', '2026-12-18', '5', '100');

        (new SyncOrderDrs)->handle();

        $one = $this->row('CRS1');
        $this->assertSame(['2026-12-17', '2026-12-19', 1], [$one->delivered_on, $one->last_delivered_on, (int) $one->drs_complete]);
        $two = $this->row('CRS2');
        $this->assertSame(['2026-12-18', 0], [$two->delivered_on, (int) $two->drs_complete]);
        $this->assertSame(['CRS1 DR-A 2026-12-17 500.00', 'CRS1 DR-B 2026-12-19 500.00', 'CRS2 DR-C 2026-12-18 500.00'],
            DB::table('order_drs')->orderBy('dr_no')->get()->map(fn ($d) => "{$d->shopify_order_name} {$d->dr_no} {$d->received_on} ".number_format((float) $d->delivered_value, 2, '.', ''))->all());

        $run = SyncRun::where('type', 'order_drs')->sole();
        $this->assertSame(['done', 2, 1, 3, 2, 1], [$run->status, $run->counts['orders'], $run->counts['calls'], $run->counts['drs'], $run->counts['delivered'], $run->counts['complete']]);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Ocp-Apim-Subscription-Key', 'test-key') && $this->asked($r) === ['CRS1', 'CRS2']);
        $this->assertSame(1, DB::table('api_logs')->where('system', 'erp')->where('call', 'Find order DRs')->count());
        $this->assertStringNotContainsString('test-key', (string) DB::table('api_logs')->pluck('request')->implode(' '));
    }

    public function test_due_orders_wait_three_days_after_shipping_then_six_hours_between_checks_and_run_now_skips_both(): void
    {
        $this->order('CRS1', ['fulfilled_at' => '2026-12-20 11:00:00']); // 3 days ago: due
        $this->order('CRS2', ['fulfilled_at' => '2026-12-21 12:00:00']); // 2 days ago: too soon
        $this->order('CRS3', ['fulfilled_at' => null]); // not shipped
        $this->order('CRS4', ['cancelled_at' => '2026-12-16 10:00:00']);
        $this->order('CRS5', ['drs_complete' => true]);

        (new SyncOrderDrs)->handle();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $this->asked($r) === ['CRS1']);
        $this->assertNotNull($this->row('CRS1')->drs_checked_at); // no DR yet: asked, and asked again later

        $this->travel(5)->hours();
        (new SyncOrderDrs)->handle();
        Http::assertSentCount(1); // inside the 6 hours: nothing due, no call, no run row
        $this->assertSame(1, SyncRun::where('type', 'order_drs')->count());

        (new SyncOrderDrs(force: true))->handle(); // Run now
        Http::assertSent(fn (Request $r) => $this->asked($r) === ['CRS2', 'CRS1']);

        $this->travel(5)->hours();
        (new SyncOrderDrs)->handle(); // 5 hours after Run now asked both: nothing due
        Http::assertSentCount(2);

        $this->travel(1)->hours();
        (new SyncOrderDrs)->handle(); // 6 hours: both again
        Http::assertSent(fn (Request $r) => $this->asked($r) === ['CRS2', 'CRS1']);
        Http::assertSentCount(3);
    }

    public function test_an_order_is_asked_until_60_days_after_shipping_and_an_older_one_only_once(): void
    {
        $this->order('CRS1', ['fulfilled_at' => '2026-10-24 12:00:00']); // 60 days ago today
        $this->order('CRS2', ['fulfilled_at' => '2026-09-01 12:00:00']); // older, never asked

        (new SyncOrderDrs)->handle();
        Http::assertSent(fn (Request $r) => $this->asked($r) === ['CRS1', 'CRS2']);

        $this->travel(7)->hours();
        (new SyncOrderDrs(force: true))->handle();
        Http::assertSentCount(1); // both past 60 days and asked once: even Run now leaves them
    }

    public function test_orders_go_in_batches_of_25_and_a_failed_batch_waits_for_the_next_run(): void
    {
        foreach (range(1, 30) as $i) {
            $this->order('CRS'.(100 + $i), ['fulfilled_at' => '2026-12-15 10:'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).':00']);
        }
        $this->errors = 1;

        (new SyncOrderDrs)->handle();

        Http::assertSentCount(2);
        $this->assertSame(5, DB::table('orders')->whereNotNull('drs_checked_at')->count()); // the 25 of the failed call stay due
        $run = SyncRun::where('type', 'order_drs')->sole();
        $this->assertSame(['done', 2, 1], [$run->status, $run->counts['calls'], $run->counts['failed_calls']]);
        $this->assertSame(1, DB::table('api_logs')->where('ok', false)->count());
    }

    public function test_a_run_where_every_call_fails_is_recorded_as_failed_and_changes_nothing(): void
    {
        $this->order('CRS1');
        $this->errors = 99;

        (new SyncOrderDrs)->handle();

        $this->assertSame('failed', SyncRun::where('type', 'order_drs')->sole()->status);
        $this->assertNull($this->row('CRS1')->drs_checked_at);
    }

    public function test_a_date_after_today_is_not_a_delivery_yet(): void
    {
        $this->order('CRS1');
        $this->ra = ['CRS1' => ['DR-A']];
        $this->dr('DR-A', '2026-12-30');

        (new SyncOrderDrs)->handle();

        $this->assertSame([null, 0], [$this->row('CRS1')->delivered_on, (int) $this->row('CRS1')->drs_complete]);
        $this->assertNull(DB::table('order_drs')->value('received_on'));
    }

    public function test_a_dr_bos_does_not_have_yet_is_kept_without_a_date(): void
    {
        $this->order('CRS1');
        $this->ra = ['CRS1' => ['DR-NEW']];

        (new SyncOrderDrs)->handle();

        $this->assertSame(['DR-NEW', null], [DB::table('order_drs')->value('dr_no'), DB::table('order_drs')->value('received_on')]);
        $this->assertNull($this->row('CRS1')->delivered_on);
    }

    public function test_nothing_is_asked_while_the_switch_is_off_or_the_api_is_not_set_up(): void
    {
        $this->order('CRS1');
        Setting::create(['key' => 'drs_sync_on', 'value' => false]);
        (new SyncOrderDrs(force: true))->handle();

        Setting::whereKey('drs_sync_on')->update(['value' => json_encode(true)]);
        config(['services.azure_ra.key' => null]);
        (new SyncOrderDrs(force: true))->handle();

        Http::assertNothingSent();
        $this->assertSame(0, SyncRun::count());
    }

    public function test_one_order_is_asked_with_eq_and_a_quote_is_doubled(): void
    {
        $this->order("CRS'1");

        (new SyncOrderDrs)->handle();

        Http::assertSent(function (Request $r) {
            parse_str(parse_url($r->url(), PHP_URL_QUERY), $q);

            return $q['$filter'] === "po_no eq 'CRS''1'";
        });
    }
}
