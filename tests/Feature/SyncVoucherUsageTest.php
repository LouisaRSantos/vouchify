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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<string, int> $usage node id => usage count; an id left out is a code Shopify does not know */
    private function fakeShopify(array $usage, ?string $order = '#9001', bool $fail = false): void
    {
        Http::fake(function (Request $req) use ($usage, $order, $fail) {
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

            return Http::response(['data' => ['orders' => ['nodes' => $order ? [['name' => $order]] : []]]]);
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

    private function sync(): void
    {
        app()->call([new SyncVoucherUsage, 'handle']);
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
    }
}
