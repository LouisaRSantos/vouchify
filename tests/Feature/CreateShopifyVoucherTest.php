<?php

namespace Tests\Feature;

use App\Jobs\CreateShopifyVoucher;
use App\Models\Customer;
use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\SyncRun;
use App\Models\Voucher;
use App\Models\VoucherRequest;
use App\Support\Shopify;
use App\Support\VoucherCode;
use Database\Seeders\IssueTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Tests never reach Shopify: every call is faked, and a stray call fails the test (docs/shopify.md). */
class CreateShopifyVoucherTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{query: string, variables: array}> every GraphQL call the fake saw */
    private array $calls = [];

    private int $tokens = 0;

    private int $created = 0;

    private array $over = []; // what the fake answers; a test can change it between runs

    private int $unauthorized = 0; // how many GraphQL calls answer 401 before working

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

    private function fakeShopify(array $over = []): void
    {
        $this->over = $over;
        Http::fake(function (Request $req) {
            $over = $this->over;
            if (str_contains($req->url(), 'oauth/access_token')) {
                return Http::response(['access_token' => 'tok'.++$this->tokens]);
            }
            if ($this->unauthorized-- > 0) {
                return Http::response([], 401);
            }
            $q = $req->data()['query'];
            $this->calls[] = ['query' => $q, 'variables' => $req->data()['variables']];

            return Http::response(['data' => match (true) {
                str_contains($q, 'codeDiscountNodeByCode') => ['codeDiscountNodeByCode' => $over['existing'] ?? null],
                str_contains($q, 'customers(') => ['customers' => ['nodes' => $over['customers'] ?? [['id' => 'gid://shopify/Customer/777', 'email' => 'maria@example.com']]]],
                str_contains($q, 'discountCodeBasicCreate') => ['discountCodeBasicCreate' => $over['create'] ?? ['codeDiscountNode' => ['id' => 'gid://shopify/DiscountCodeNode/'.(100 + ++$this->created)], 'userErrors' => []]],
            }]);
        });
    }

    private function calls(string $needle): array
    {
        return array_values(array_filter($this->calls, fn ($c) => str_contains($c['query'], $needle)));
    }

    private function approved(string $dr = 'MADBDR0000004902', string $amount = '660.00', array $over = [], ?Customer $customer = null): VoucherRequest
    {
        $customer ??= Customer::firstOrCreate(['email' => 'maria@example.com'], ['name' => 'Maria Santos']);

        $req = VoucherRequest::create([
            'ticket_no' => 'RTV-1-'.substr($dr, -6).random_int(0, 999), 'customer_id' => $customer->id, 'dr_no' => $dr, 'customer_dr' => $dr,
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-18', 'pcs_claimed' => 75, 'source' => 'customer', 'stage' => 'approved',
            'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'), ...$over,
        ]);
        $req->forceFill(['amount_approved' => $amount, 'approved_at' => now()])->save();

        return $req;
    }

    /** A code Shopify already holds, as findCode() asks for it: Maria's (777), 660 pesos, unused, unless a test says otherwise. */
    private function existing(array $over = []): array
    {
        return ['id' => 'gid://shopify/DiscountCodeNode/1389042892991', 'codeDiscount' => [
            'status' => 'ACTIVE', 'asyncUsageCount' => 0, 'context' => ['customers' => [['id' => 'gid://shopify/Customer/777']]],
            'customerGets' => ['value' => ['amount' => ['amount' => '660.0']]], ...$over,
        ]];
    }

    private function run_(): void
    {
        app()->call([new CreateShopifyVoucher, 'handle']);
    }

    public function test_an_approved_request_gets_its_code_and_becomes_issued(): void
    {
        $this->fakeShopify();
        $req = $this->approved();

        $this->run_();

        $v = Voucher::where('request_id', $req->id)->first();
        $this->assertSame('MAD004902', $v->code);
        $this->assertSame('active', $v->status);
        $this->assertSame('660.00', $v->amount);
        $this->assertSame('gid://shopify/DiscountCodeNode/101', $v->shopify_discount_id);
        $this->assertNotNull($v->issued_at);
        $this->assertSame('issued', $req->fresh()->stage);

        $e = RequestEvent::where('request_id', $req->id)->where('action', 'code_created')->first();
        $this->assertSame(['system', 'approved', 'issued'], [$e->actor_type, $e->from_stage, $e->to_stage]);
        $this->assertSame(['created' => 1, 'adopted' => 0, 'covered' => 0, 'failed' => 0], SyncRun::where('type', 'shopify_voucher')->first()->counts);
    }

    public function test_the_code_is_made_like_the_existing_vouchers(): void
    {
        $this->fakeShopify();
        $this->approved();

        $this->run_();

        $d = $this->calls('discountCodeBasicCreate')[0]['variables']['d'];
        $this->assertSame('MAD004902', $d['code']);
        $this->assertSame('MAD004902', $d['title']);
        $this->assertSame('660.00', $d['customerGets']['value']['discountAmount']['amount']);
        $this->assertFalse($d['customerGets']['value']['discountAmount']['appliesOnEachItem']);
        $this->assertSame(['gid://shopify/Customer/777'], $d['context']['customers']['add']);
        $this->assertSame(1, $d['usageLimit']);
        $this->assertTrue($d['appliesOncePerCustomer']);
        $this->assertNull($d['endsAt']);
        $this->assertSame(['orderDiscounts' => true, 'productDiscounts' => false, 'shippingDiscounts' => false], $d['combinesWith']);
        $this->assertArrayNotHasKey('minimumRequirement', $d);
    }

    public function test_the_customers_shopify_id_is_found_by_email_and_saved_as_text(): void
    {
        $this->fakeShopify();
        $req = $this->approved();

        $this->run_();

        $this->assertSame('777', Customer::find($req->customer_id)->shopify_customer_id);
        $this->assertCount(1, $this->calls('customers('));
    }

    public function test_a_customer_with_a_shopify_id_is_not_looked_up(): void
    {
        $this->fakeShopify();
        $c = Customer::create(['email' => 'maria@example.com', 'name' => 'Maria']);
        $c->forceFill(['shopify_customer_id' => '999'])->save();
        $this->approved(customer: $c);

        $this->run_();

        $this->assertCount(0, $this->calls('customers('));
        $this->assertSame(['gid://shopify/Customer/999'], $this->calls('discountCodeBasicCreate')[0]['variables']['d']['context']['customers']['add']);
    }

    public function test_a_customer_missing_in_shopify_fails_the_voucher_and_keeps_the_request_approved(): void
    {
        $this->fakeShopify(['customers' => []]);
        $req = $this->approved();

        $this->run_();

        $v = Voucher::where('request_id', $req->id)->first();
        $this->assertSame('failed', $v->status);
        $this->assertSame(1, $v->attempts);
        $this->assertStringContainsString('not found in Shopify', $v->error);
        $this->assertSame('approved', $req->fresh()->stage);
        $this->assertCount(0, $this->calls('discountCodeBasicCreate'));
        $this->assertTrue(RequestEvent::where('request_id', $req->id)->where('action', 'code_failed')->exists());
    }

    public function test_user_errors_are_a_failure(): void
    {
        $this->fakeShopify(['create' => ['codeDiscountNode' => null, 'userErrors' => [['field' => ['code'], 'message' => 'Code must be unique.']]]]);
        $req = $this->approved();

        $this->run_();

        $v = Voucher::where('request_id', $req->id)->first();
        $this->assertSame('failed', $v->status);
        $this->assertNull($v->shopify_discount_id);
        $this->assertStringContainsString('Code must be unique.', $v->error);
        $this->assertSame('approved', $req->fresh()->stage);
        $this->assertSame(['created' => 0, 'adopted' => 0, 'covered' => 0, 'failed' => 1], SyncRun::first()->counts);
    }

    public function test_a_failed_voucher_waits_15_minutes_then_retries_and_succeeds(): void
    {
        $this->fakeShopify(['create' => ['codeDiscountNode' => null, 'userErrors' => [['message' => 'Down.']]]]);
        $req = $this->approved();
        $this->run_();
        $this->assertCount(1, $this->calls('discountCodeBasicCreate'));

        Carbon::setTestNow('2026-12-21 09:10:00');
        $this->run_(); // too soon
        $this->assertCount(1, $this->calls('discountCodeBasicCreate'));

        $this->over = []; // Shopify is back
        Carbon::setTestNow('2026-12-21 09:16:00');
        $this->run_();

        $this->assertSame('active', Voucher::where('request_id', $req->id)->value('status'));
        $this->assertSame('issued', $req->fresh()->stage);
        $this->assertSame(1, Voucher::count());
    }

    public function test_a_three_hour_outage_ends_with_the_voucher_and_one_event_per_reason(): void
    {
        $this->fakeShopify(['create' => ['codeDiscountNode' => null, 'userErrors' => [['message' => 'Down.']]]]);
        $req = $this->approved();

        $end = now()->addHours(3);
        for (; now()->lt($end); Carbon::setTestNow(now()->addMinute())) {
            $this->run_(); // the scheduler, every minute
        }

        $this->assertCount(6, $this->calls('discountCodeBasicCreate')); // at 0, 15, 30, 45 and 60 minutes, then an hour later
        $this->assertSame(1, RequestEvent::where('request_id', $req->id)->where('action', 'code_failed')->count()); // the same reason is told once

        $this->over['create']['userErrors'][0]['message'] = 'Busy.'; // another reason is news
        $this->run_();
        $this->assertSame(['Shopify refused the code: Down.', 'Shopify refused the code: Busy.'],
            RequestEvent::where('request_id', $req->id)->where('action', 'code_failed')->orderBy('id')->pluck('note')->all());

        $this->over = []; // Shopify is back
        Carbon::setTestNow(now()->addHour());
        $this->run_();
        $this->assertSame(['issued', 'active', null], [$req->fresh()->stage, Voucher::sole()->status, Voucher::sole()->error]);
    }

    public function test_the_attempts_of_a_voucher_that_never_works_stay_inside_their_column(): void
    {
        $this->fakeShopify(['customers' => []]);
        $this->approved();
        $this->run_();
        Voucher::query()->update(['attempts' => 250, 'updated_at' => now()->subHours(2)]);

        $this->run_();

        $this->assertSame([250, 'failed'], [Voucher::sole()->attempts, Voucher::sole()->status]);
        $this->assertTrue(Voucher::sole()->updated_at->eq(now()));
    }

    public function test_new_requests_go_before_retries(): void
    {
        $this->fakeShopify(['customers' => []]);
        foreach (range(1, CreateShopifyVoucher::PER_RUN) as $n) {
            $this->approved('MADBDR'.str_pad((string) (3000 + $n), 10, '0', STR_PAD_LEFT));
        }
        $this->run_();
        Carbon::setTestNow(now()->addMinutes(20));
        $this->over = [];
        $fresh = $this->approved('MADBDR0000004000');

        $this->run_();

        $this->assertSame('issued', $fresh->fresh()->stage);
    }

    public function test_a_retry_uses_the_amount_approved_now(): void
    {
        $this->fakeShopify(['customers' => []]);
        $req = $this->approved();
        $this->run_();
        $req->forceFill(['amount_approved' => '700.00'])->save(); // rejected, reopened and approved again while the old row was still there
        $this->over = [];
        Carbon::setTestNow(now()->addMinutes(20));

        $this->run_();

        $this->assertSame(['active', '700.00'], [Voucher::sole()->status, Voucher::sole()->amount]);
        $this->assertSame('700.00', $this->calls('discountCodeBasicCreate')[0]['variables']['d']['customerGets']['value']['discountAmount']['amount']);
    }

    public function test_a_request_rejected_between_the_read_and_the_retry_gets_no_code(): void
    {
        $this->fakeShopify(['customers' => []]);
        $req = $this->approved();
        $this->run_();
        $this->calls = $this->over = [];
        Carbon::setTestNow(now()->addMinutes(20));
        // the admin's reject lands right after the job read its work
        $done = false;
        DB::listen(function ($q) use ($req, &$done) {
            if (! $done && str_starts_with($q->sql, 'insert into "sync_runs"')) {
                $done = true;
                DB::table('voucher_requests')->where('id', $req->id)->update(['stage' => 'rejected']);
            }
        });

        $this->run_();

        $this->assertTrue($done);
        $this->assertSame([], $this->calls);
        $this->assertSame(['rejected', 'failed'], [$req->fresh()->stage, Voucher::sole()->status]);
    }

    public function test_a_code_that_already_exists_in_shopify_is_linked_not_created(): void
    {
        $this->fakeShopify(['existing' => $this->existing()]);
        $req = $this->approved();

        $this->run_();

        $this->assertCount(0, $this->calls('discountCodeBasicCreate'));
        $this->assertSame('gid://shopify/DiscountCodeNode/1389042892991', Voucher::where('request_id', $req->id)->value('shopify_discount_id'));
        $this->assertSame('issued', $req->fresh()->stage);
        $this->assertTrue(RequestEvent::where('request_id', $req->id)->where('action', 'code_created')->first()->meta['adopted']);
        $this->assertSame(1, SyncRun::first()->counts['adopted']);
    }

    public function test_a_code_that_is_not_this_customers_for_this_amount_and_unused_is_never_linked(): void
    {
        $someone = [['id' => 'gid://shopify/Customer/888']];
        $maria = [['id' => 'gid://shopify/Customer/777']];
        $cases = [
            'for another customer' => ['context' => ['customers' => $someone]],
            'for another customer.' => ['context' => ['customers' => [...$maria, ...$someone]]],
            'already used' => ['asyncUsageCount' => 1],
            'for ₱1,660.00, not ₱660.00' => ['customerGets' => ['value' => ['amount' => ['amount' => '1660.0']]]],
            'switched off' => ['status' => 'EXPIRED'],
            'not as a peso amount for one customer' => ['context' => []], // everyone's code
            'not as a peso amount' => ['customerGets' => ['value' => []]], // a percentage
            'not as a peso amount for one' => ['asyncUsageCount' => null],
        ];
        $n = 4000;
        foreach ($cases as $why => $over) {
            $this->fakeShopify(['existing' => $this->existing($over)]);
            $req = $this->approved('MADBDR000000'.++$n);

            $this->run_();

            $v = Voucher::where('request_id', $req->id)->sole();
            $this->assertSame(['failed', null, 'approved'], [$v->status, $v->shopify_discount_id, $req->fresh()->stage], $why);
            $this->assertStringContainsString($why, $v->error);
            $this->assertStringContainsString("MAD00{$n}", $v->error);
        }
        $this->assertCount(0, $this->calls('discountCodeBasicCreate'));

        // staff put the code right in Shopify: the next try links it
        $this->fakeShopify(['existing' => $this->existing()]);
        Carbon::setTestNow(now()->addHour());
        $this->run_();
        $this->assertSame('issued', VoucherRequest::orderBy('id')->first()->stage);
    }

    public function test_running_twice_makes_one_voucher_and_one_shopify_code(): void
    {
        $this->fakeShopify();
        $this->approved();

        $this->run_();
        $this->run_();

        $this->assertSame(1, Voucher::count());
        $this->assertCount(1, $this->calls('discountCodeBasicCreate'));
        $this->assertSame(1, SyncRun::count()); // the second run found nothing to do
    }

    public function test_only_approved_requests_are_picked_up(): void
    {
        $this->fakeShopify();
        foreach (['filed', 'returned', 'endorsed', 'issued', 'rejected', 'covered'] as $i => $stage) {
            $this->approved('MADBDR000000'.(1000 + $i), over: ['stage' => $stage]);
        }

        $this->run_();

        $this->assertSame(0, Voucher::count());
        $this->assertSame([], $this->calls);
    }

    public function test_a_run_makes_at_most_ten_codes(): void
    {
        $this->fakeShopify();
        foreach (range(1, 12) as $n) {
            $this->approved('MADBDR'.str_pad((string) (2000 + $n), 10, '0', STR_PAD_LEFT));
        }

        $this->run_();
        $this->assertSame(10, Voucher::count());
        $this->assertCount(10, $this->calls('discountCodeBasicCreate'));

        $this->run_(); // the next minute takes the rest
        $this->assertSame(12, Voucher::count());
        $this->assertSame(12, VoucherRequest::where('stage', 'issued')->count());
    }

    public function test_a_dr_with_no_number_fails_once_and_is_never_retried(): void
    {
        $this->fakeShopify();
        $req = $this->approved('VICBDR');

        $this->run_();

        $v = Voucher::where('request_id', $req->id)->first();
        $this->assertSame('failed', $v->status);
        $this->assertNull($v->code);
        Carbon::setTestNow(now()->addDay());
        $this->run_();
        $this->assertSame(1, $v->fresh()->attempts);
        $this->assertSame([], $this->calls);
    }

    /** An issued request (the old sheet's, or an RA one) that already holds the voucher of $dr. */
    private function vouchered(string $dr, string $ticket): VoucherRequest
    {
        $old = $this->approved($dr, over: ['stage' => 'issued', 'source' => 'import', 'customer_dr' => null, 'ticket_no' => $ticket]);
        Voucher::create(['request_id' => $old->id, 'customer_id' => $old->customer_id, 'dr_no' => $dr, 'code' => VoucherCode::forDr($dr), 'amount' => '5.00', 'status' => 'active']);

        return $old;
    }

    public function test_a_request_whose_delivery_already_has_a_voucher_is_covered_by_the_request_holding_it(): void
    {
        $this->fakeShopify();
        $old = $this->vouchered('MADBDR0000004902', 'RTV-9-4902');
        $dup = $this->approved('MADBDR0000004902', over: ['customer_dr' => 'MADBDR0000004902X']);

        $this->run_();

        $this->assertSame(['covered', $old->id], [$dup->fresh()->stage, $dup->fresh()->covered_by_id]);
        $this->assertSame(1, Voucher::count());
        $event = RequestEvent::where('request_id', $dup->id)->sole();
        $this->assertSame(['covered', 'system', 'approved', 'covered'], [$event->action, $event->actor_type, $event->from_stage, $event->to_stage]);
        $this->assertStringContainsString('RTV-9-4902', $event->note);
        $this->assertStringNotContainsString('MAD004902', $event->note); // the other customer's code is not shown
        $this->assertSame([], $this->calls);
        $run = SyncRun::sole();
        $this->assertSame(['done', 1, 0], [$run->status, $run->counts['covered'], $run->counts['failed']]);

        $this->assertMaxQueries(1, fn () => $this->run_()); // no longer approved: an idle run
        $this->assertSame(1, SyncRun::count());
    }

    public function test_the_same_code_from_other_zero_padding_is_the_same_delivery(): void
    {
        $this->fakeShopify();
        $old = $this->vouchered('MADBDR0000037690', 'RTV-9-37690');
        $dup = $this->approved('MADBDR37690', over: ['customer_dr' => 'MADBDR37690']);

        $this->run_();

        $this->assertSame(['covered', $old->id], [$dup->fresh()->stage, $dup->fresh()->covered_by_id]);
        $this->assertSame(1, Voucher::count());
    }

    public function test_two_approvals_of_one_delivery_in_the_same_minute_end_with_one_voucher_and_the_later_covered(): void
    {
        $this->fakeShopify();
        $ra = $this->approved('MADBDR0000004902', over: ['source' => 'ra', 'customer_dr' => null, 'ticket_no' => 'RTV-1-4902-RA']);
        $ra->forceFill(['approved_at' => now()->subSeconds(20)])->save();
        $claim = $this->approved('MADBDR4902', over: ['customer_dr' => 'MAD004902']);

        $this->run_();

        $this->assertSame('issued', $ra->fresh()->stage);
        $this->assertSame(['covered', $ra->id], [$claim->fresh()->stage, $claim->fresh()->covered_by_id]);
        $this->assertCount(1, $this->calls('discountCodeBasicCreate'));
        $this->assertSame(1, Voucher::count());
        $this->assertSame(0, RequestEvent::where('action', 'code_failed')->count());
    }

    public function test_ten_requests_that_can_never_get_a_voucher_do_not_hold_up_the_next_one(): void
    {
        $this->fakeShopify();
        foreach (range(1, CreateShopifyVoucher::PER_RUN) as $n) {
            $dr = 'MADBDR'.str_pad((string) (3000 + $n), 10, '0', STR_PAD_LEFT);
            $this->vouchered($dr, "RTV-9-{$n}");
            $this->approved($dr, over: ['customer_dr' => $dr.'X'])->forceFill(['approved_at' => now()->subHour()])->save();
        }
        $fresh = $this->approved('MADBDR0000004000');

        $this->run_();
        $this->run_();

        $this->assertSame('issued', $fresh->fresh()->stage);
        $this->assertSame(CreateShopifyVoucher::PER_RUN, VoucherRequest::where('stage', 'covered')->count());
        $this->assertSame(['done', 'done'], SyncRun::orderBy('id')->pluck('status')->all());
    }

    public function test_a_run_is_failed_only_when_nothing_in_it_succeeded(): void
    {
        $this->fakeShopify();
        $this->approved('MADBDR0000004902', '0.00'); // fails: the amount is not above 0
        $this->approved('MADBDR0000004903');

        $this->run_();

        $run = SyncRun::sole();
        $this->assertSame(['done', 1, 1], [$run->status, $run->counts['created'], $run->counts['failed']]);
        $this->assertNull($run->error);

        $this->approved('MADBDR0000004904', '0.00');
        $this->run_();

        $run = SyncRun::latest('id')->first();
        $this->assertSame(['failed', 0, 1], [$run->status, $run->counts['created'], $run->counts['failed']]);
        $this->assertNotNull($run->error);
    }

    public function test_an_expired_token_is_renewed_once_and_the_call_retried(): void
    {
        $this->unauthorized = 1;
        $this->fakeShopify();
        $this->approved();

        $this->run_();

        $this->assertSame(2, $this->tokens);
        $this->assertSame('active', Voucher::first()->status);
    }

    public function test_the_token_is_cached_between_calls(): void
    {
        $this->fakeShopify();
        $this->approved();
        $this->approved('VICBDR0000004363');

        $this->run_();

        $this->assertSame(1, $this->tokens);
    }

    public function test_a_run_with_nothing_to_do_is_one_query_and_no_shopify_call(): void
    {
        $this->fakeShopify();

        $this->assertMaxQueries(1, fn () => $this->run_());

        $this->assertSame(0, SyncRun::count());
        Http::assertNothingSent();
    }

    public function test_a_network_failure_is_a_failed_voucher_without_secrets(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 6 secret-host'));
        $req = $this->approved();

        $this->run_();

        $v = Voucher::where('request_id', $req->id)->first();
        $this->assertSame('failed', $v->status);
        $this->assertStringNotContainsString('secret-host', $v->error);
        $this->assertSame('approved', $req->fresh()->stage);
    }

    public function test_the_client_never_runs_in_a_request(): void
    {
        // The job is the only caller of the Shopify client (docs/optimization.md: no external HTTP in a request path).
        $uses = collect(glob(app_path('Http/**/*.php')))->merge(glob(app_path('Http/*/*.php')))
            ->filter(fn ($f) => str_contains(file_get_contents($f), Shopify::class) || str_contains(file_get_contents($f), 'Support\\Shopify'));

        $this->assertCount(0, $uses);
    }
}
