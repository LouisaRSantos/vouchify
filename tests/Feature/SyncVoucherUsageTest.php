<?php

namespace Tests\Feature;

use App\Jobs\SyncVoucherUsage;
use App\Models\Customer;
use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\SyncRun;
use App\Models\Voucher;
use App\Models\VoucherRequest;
use Database\Seeders\IssueTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** Tests never reach Shopify: every call is faked, and a stray call fails the test (docs/shopify.md). */
class SyncVoucherUsageTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> the GraphQL queries the fake saw */
    private array $calls = [];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IssueTypeSeeder::class);
        Carbon::setTestNow('2026-12-21 09:00:00');
        config(['services.shopify' => ['shop' => 'test-shop', 'client_id' => 'id', 'client_secret' => 'secret', 'api_version' => '2026-10']]);
        Http::preventStrayRequests();
        Sleep::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, int>  $usage  node id => usage count; an id left out is a code Shopify does not know
     * @param  string|null  $order  the order that used every code; `{code}` in it becomes the code that was asked for
     */
    private function fakeShopify(array $usage, ?string $order = '#9001', bool $fail = false, bool $failOrders = false): void
    {
        Http::fake(function (Request $req) use ($usage, $order, $fail, $failOrders) {
            if (str_contains($req->url(), 'oauth/access_token')) {
                return Http::response(['access_token' => 'tok']);
            }
            $q = $req->data()['query'];
            $this->calls[] = $q;
            if ($fail) {
                return Http::response([], 500);
            }
            if (str_contains($q, 'nodes(ids')) {
                $nodes = [];
                foreach ($req->data()['variables']['ids'] as $id) {
                    if (isset($usage[$id])) {
                        $nodes[] = ['id' => $id, 'codeDiscount' => ['asyncUsageCount' => $usage[$id]]];
                    }
                }

                return Http::response(['data' => ['nodes' => $nodes]]);
            }

            if ($failOrders) {
                return Http::response([], 500);
            }

            // q0, q1... are asked as o0, o1...: `discount_code:"MAD000001"`
            $answer = [];
            foreach ($req->data()['variables'] as $k => $v) {
                $answer['o'.substr($k, 1)] = ['nodes' => $order ? [['name' => str_replace('{code}', substr($v, 15, -1), $order)]] : []];
            }

            return Http::response(['data' => $answer]);
        });
    }

    private function issued(string $stage = 'issued', string $status = 'active'): Voucher
    {
        $this->n++;
        $c = Customer::firstOrCreate(['email' => "c{$this->n}@example.com"], ['name' => "Customer {$this->n}"]);
        $dr = sprintf('MADBDR%010d', $this->n);
        $req = VoucherRequest::create([
            'ticket_no' => "RTV-1-{$this->n}", 'customer_id' => $c->id, 'dr_no' => $dr, 'customer_dr' => $dr, 'shopify_order_name' => 'CRS1',
            'dr_date' => '2026-12-18', 'pcs_claimed' => 10, 'source' => 'customer', 'stage' => $stage,
            'issue_type_id' => IssueType::where('code', 'wrong_sku_delivered')->value('id'),
        ]);

        return Voucher::create([
            'request_id' => $req->id, 'customer_id' => $c->id, 'dr_no' => $dr, 'code' => sprintf('MAD%06d', $this->n), 'amount' => '660.00',
            'status' => $status, 'shopify_discount_id' => "gid://shopify/DiscountCodeNode/{$this->n}",
        ]);
    }

    private function sync(int $seconds = SyncVoucherUsage::SECONDS): void
    {
        app()->call([new SyncVoucherUsage($seconds), 'handle']);
    }

    public function test_a_used_code_marks_the_voucher_and_moves_the_request(): void
    {
        $v = $this->issued();
        $this->fakeShopify([$v->shopify_discount_id => 1]);

        $this->sync();

        $v->refresh();
        $this->assertSame('used', $v->status);
        $this->assertSame('#9001', $v->used_order_name);
        $this->assertNotNull($v->used_at);
        $req = VoucherRequest::find($v->request_id);
        $this->assertSame('used', $req->stage);
        $this->assertSame('Used', VoucherRequest::STAGE_LABELS[$req->stage]);

        $e = RequestEvent::where('request_id', $v->request_id)->where('action', 'code_used')->first();
        $this->assertSame(['system', 'issued', 'used'], [$e->actor_type, $e->from_stage, $e->to_stage]);
        $this->assertSame(['checked' => 1, 'used' => 1, 'missing' => 0], SyncRun::where('type', 'shopify_usage')->first()->counts);
    }

    public function test_a_malformed_discount_id_is_skipped_and_does_not_stop_the_others(): void
    {
        $bad = $this->issued();
        $bad->update(['shopify_discount_id' => 'gid://shopify/DiscountCodeNode/']);
        $good = $this->issued();
        $this->fakeShopify([$good->shopify_discount_id => 1]);

        $this->sync();

        $this->assertSame('active', $bad->fresh()->status);
        $this->assertSame('used', $good->fresh()->status);
        $this->assertSame(['checked' => 1, 'used' => 1, 'missing' => 0], SyncRun::where('type', 'shopify_usage')->first()->counts);
        $this->assertSame('done', SyncRun::where('type', 'shopify_usage')->first()->status);
    }

    public function test_an_unused_code_stays_active_and_is_only_stamped_checked(): void
    {
        $v = $this->issued();
        $this->fakeShopify([$v->shopify_discount_id => 0]);

        $this->sync();

        $v->refresh();
        $this->assertSame('active', $v->status);
        $this->assertNotNull($v->checked_at);
        $this->assertSame('issued', VoucherRequest::find($v->request_id)->stage);
        $this->assertSame(0, RequestEvent::where('action', 'code_used')->count());
    }

    public function test_the_used_mark_is_kept_when_the_order_is_not_there_yet(): void
    {
        $v = $this->issued();
        $this->fakeShopify([$v->shopify_discount_id => 1], order: null);

        $this->sync();

        $this->assertSame('used', $v->fresh()->status);
        $this->assertNull($v->fresh()->used_order_name);
    }

    public function test_running_twice_writes_one_event_and_asks_nothing_for_a_used_code(): void
    {
        $v = $this->issued();
        $this->fakeShopify([$v->shopify_discount_id => 1]);

        $this->sync();
        $this->calls = [];
        $this->sync();

        $this->assertSame(1, RequestEvent::where('action', 'code_used')->count());
        $this->assertSame([], $this->calls);
    }

    public function test_a_request_that_is_not_issued_is_left_alone(): void
    {
        $v = $this->issued(stage: 'approved');
        $this->fakeShopify([$v->shopify_discount_id => 1]);

        $this->sync();

        $this->assertSame('used', $v->fresh()->status);
        $this->assertSame('approved', VoucherRequest::find($v->request_id)->stage);
        $this->assertSame(0, RequestEvent::where('action', 'code_used')->count());
    }

    public function test_a_code_shopify_does_not_know_stays_active_with_the_error(): void
    {
        $v = $this->issued();
        $this->fakeShopify([]);

        $this->sync();

        $this->assertSame('active', $v->fresh()->status);
        $this->assertSame('The code was not found in Shopify.', $v->fresh()->error);
        $this->assertSame(1, SyncRun::where('type', 'shopify_usage')->first()->counts['missing']);
    }

    public function test_a_shopify_failure_changes_nothing_and_fails_the_run(): void
    {
        $v = $this->issued();
        $this->fakeShopify([$v->shopify_discount_id => 1], fail: true);

        $this->sync();

        $this->assertSame('active', $v->fresh()->status);
        $this->assertSame('issued', VoucherRequest::find($v->request_id)->stage);
        $run = SyncRun::where('type', 'shopify_usage')->first();
        $this->assertSame('failed', $run->status);
        $this->assertSame('Shopify answered HTTP 500.', $run->error);
    }

    public function test_nothing_active_means_no_shopify_call_and_no_run(): void
    {
        $this->issued(status: 'failed');
        $this->fakeShopify([]);

        $this->sync();

        Http::assertNothingSent();
        $this->assertSame(0, SyncRun::count());
    }

    public function test_codes_are_asked_100_at_a_time(): void
    {
        for ($i = 0; $i < 105; $i++) {
            $this->issued();
        }
        $this->fakeShopify([]);

        $this->sync();

        $this->assertCount(2, $this->calls); // 105 codes: 100 + 5
        $this->assertSame(105, SyncRun::where('type', 'shopify_usage')->first()->counts['checked']);
        Sleep::assertSleptTimes(1); // a pause between two calls, none before the first
    }

    /** QA-16: a run used to stop at 500 codes, so with 5,000 a used code showed as Ready for about 10 hours. */
    public function test_one_run_checks_every_active_code(): void
    {
        for ($i = 0; $i < 620; $i++) {
            $this->issued();
        }
        $last = Voucher::orderByDesc('id')->first();
        $this->fakeShopify([$last->shopify_discount_id => 1]);

        $this->sync();

        $this->assertSame('used', $last->fresh()->status);
        $this->assertSame(0, Voucher::whereNull('checked_at')->count());
    }

    public function test_a_run_whose_time_is_up_stops_and_the_next_one_starts_with_the_rest(): void
    {
        for ($i = 0; $i < 105; $i++) {
            $this->issued();
        }
        $this->fakeShopify(Voucher::pluck('shopify_discount_id')->mapWithKeys(fn ($id) => [$id => 0])->all());

        $this->sync(seconds: 0); // one call is always made

        $this->assertCount(1, $this->calls);
        $this->assertSame(range(101, 105), Voucher::whereNull('checked_at')->orderBy('id')->pluck('id')->all());
        $this->assertSame(['done', 100], [SyncRun::first()->status, SyncRun::first()->counts['checked']]);

        Carbon::setTestNow(now()->addHour());
        $this->sync(seconds: 0);

        $this->assertSame(0, Voucher::whereNull('checked_at')->count());
    }

    public function test_the_orders_of_used_codes_are_asked_25_at_a_time_and_each_code_gets_its_own(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->issued();
        }
        $this->fakeShopify(Voucher::pluck('shopify_discount_id')->mapWithKeys(fn ($id) => [$id => 1])->all(), order: '#{code}');

        $this->sync();

        $this->assertCount(3, $this->calls); // the usage, then 25 + 5
        foreach (Voucher::all() as $v) {
            $this->assertSame(['used', '#'.$v->code], [$v->status, $v->used_order_name]);
        }
        $this->assertSame(30, RequestEvent::where('action', 'code_used')->count());
    }

    public function test_a_failed_order_lookup_does_not_hold_back_the_used_mark(): void
    {
        $v = $this->issued();
        $this->fakeShopify([$v->shopify_discount_id => 1], failOrders: true);

        $this->sync();

        $this->assertSame(['used', null], [$v->fresh()->status, $v->fresh()->used_order_name]);
        $this->assertSame('done', SyncRun::first()->status);
    }
}
