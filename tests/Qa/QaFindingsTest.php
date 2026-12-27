<?php

namespace Tests\Qa;

use App\Jobs\CheckDrInErp;
use App\Jobs\CoverRaRequests;
use App\Jobs\CreateShopifyVoucher;
use App\Models\Customer;
use App\Models\CustomerBosCode;
use App\Models\IssueType;
use App\Models\Role;
use App\Models\SyncRun;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherRequest;
use App\Support\CacheWarmer;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * QA audit 2026-12-24 (docs/qa-report.md). Each test states the behaviour the system should have: the ones named after a finding
 * failed before its fix, the rest guard what already worked. Part of `php artisan test` since every finding here is fixed (QA-27).
 * Tests never reach Shopify: Http::preventStrayRequests and a fake.
 */
class QaFindingsTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private array $created = []; // Shopify codes the fake created

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Cache::flush();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class, SettingSeeder::class]);
        CacheWarmer::run();
        Carbon::setTestNow('2026-12-21 09:00:00');
        config(['services.shopify' => ['shop' => 'qa-test-shop', 'client_id' => 'id', 'client_secret' => 'secret', 'api_version' => '2026-10']]);
        Http::preventStrayRequests();
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'oauth/access_token')) {
                return Http::response(['access_token' => 'tok']);
            }
            if (str_contains($r['query'], 'codeDiscountNodeByCode')) {
                return Http::response(['data' => ['codeDiscountNodeByCode' => null]]);
            }
            if (str_contains($r['query'], 'discountCodeBasicCreate')) {
                $this->created[] = $r['variables']['d']['code'];

                return Http::response(['data' => ['discountCodeBasicCreate' => ['codeDiscountNode' => ['id' => 'gid://shopify/DiscountCodeNode/'.count($this->created)], 'userErrors' => []]]]);
            }

            return Http::response(['data' => []]);
        });

        Schema::connection('erp')->create('net_delivered', function (Blueprint $t) {
            $t->id();
            foreach (['dr_no', 'dr_cust_no', 'dr_item_code'] as $c) {
                $t->string($c, 50)->nullable();
            }
            foreach (['dr_unit_price', 'dr_net_qty', 'dr_net_pcs', 'dr_ret_qty', 'dr_ret_pcs', 'dr_ret_amount'] as $c) {
                $t->decimal($c, 18, 6)->nullable();
            }
            $t->date('dr_received_date')->nullable();
        });
        Schema::connection('bvap')->create('vw_items_dbase', function (Blueprint $t) {
            $t->string('i_bositemcode', 30);
            $t->text('i_ebtitemdesc');
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function staff(string $role): User
    {
        $u = User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
        Role::cached($u->role_id);

        return $u;
    }

    private function customer(): Customer
    {
        $c = new Customer;
        $c->forceFill(['email' => 'qa'.++$this->n.'@example.com', 'name' => 'QA '.$this->n, 'shopify_customer_id' => '9'.str_pad((string) $this->n, 12, '0', STR_PAD_LEFT), 'is_active' => true, 'password' => 'secret-pass-1'])->save();

        return $c;
    }

    private function actingStaff(User $u): static
    {
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $u->id]);
    }

    private function actingCustomer(Customer $c): static
    {
        app('auth')->forgetGuards();

        return $this->withSession(['login_customer_'.sha1(SessionGuard::class) => $c->id]);
    }

    private function request(array $over = []): VoucherRequest
    {
        $this->n++;
        $dr = $over['dr_no'] ?? 'QABDR'.str_pad((string) $this->n, 10, '0', STR_PAD_LEFT);

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => 'RTV-'.$this->n.'-'.$this->n, 'customer_id' => $over['customer_id'] ?? $this->customer()->id, 'dr_no' => $dr, 'customer_dr' => $dr,
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-18', 'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'),
            'pcs_claimed' => 10, 'source' => 'customer', 'stage' => 'filed', ...$over,
        ]));
    }

    private function filing(array $over = []): array
    {
        return ['order_reference' => 'CRS'.(45000 + ++$this->n), 'dr_no' => 'QABDR'.str_pad((string) $this->n, 10, '0', STR_PAD_LEFT), 'dr_date' => '2026-12-18',
            'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'), 'pcs_claimed' => 10, ...$over];
    }

    // ---------------------------------------------------------------- confirmed findings (fail until fixed)

    /** QA-01 (Critical): approvals that can never get a voucher must not stop every later approval from getting one. */
    public function test_qa01_requests_that_cannot_get_a_voucher_do_not_block_the_queue(): void
    {
        // 10 approved requests whose DR already has a voucher (e.g. the old sheet's), approved first
        for ($i = 0; $i < CreateShopifyVoucher::PER_RUN; $i++) {
            $old = $this->request(['stage' => 'issued', 'source' => 'import', 'customer_dr' => null]);
            Voucher::create(['request_id' => $old->id, 'customer_id' => $old->customer_id, 'dr_no' => $old->dr_no, 'code' => 'QA'.str_pad((string) $old->id, 6, '0', STR_PAD_LEFT), 'amount' => '5.00', 'status' => 'active']);
            $this->request(['dr_no' => $old->dr_no, 'customer_dr' => $old->dr_no.'X', 'stage' => 'approved', 'amount_approved' => '5.00', 'approved_at' => now()->subHour()]);
        }
        $fresh = $this->request(['stage' => 'approved', 'amount_approved' => '25.00', 'approved_at' => now()]);

        foreach (range(1, 3) as $_) {
            app()->call([new CreateShopifyVoucher, 'handle']);
        }

        $this->assertSame('issued', $fresh->fresh()->stage, 'A normal approval waited behind 10 requests that can never get a voucher.');
    }

    /** QA-01 (Critical): a request that cannot get its voucher is settled (covered by the holder, since 2b; or code_failed / a failed run), not silently retried forever. */
    public function test_qa01_a_request_whose_voucher_cannot_be_saved_is_reported(): void
    {
        $old = $this->request(['stage' => 'issued', 'source' => 'import', 'customer_dr' => null]);
        Voucher::create(['request_id' => $old->id, 'customer_id' => $old->customer_id, 'dr_no' => $old->dr_no, 'code' => 'QAX', 'amount' => '5.00', 'status' => 'active']);
        $dup = $this->request(['dr_no' => $old->dr_no, 'customer_dr' => $old->dr_no.'X', 'stage' => 'approved', 'amount_approved' => '5.00', 'approved_at' => now()]);

        app()->call([new CreateShopifyVoucher, 'handle']);

        $visible = DB::table('request_events')->where('request_id', $dup->id)->whereIn('action', ['code_failed', 'covered'])->exists()
            || SyncRun::where('type', 'shopify_voucher')->latest('id')->value('status') === 'failed';
        $this->assertTrue($visible, 'The voucher job reported "done" and wrote nothing on the request.');
    }

    /** QA-02 (Critical): the BOS auto-approval must not overwrite what a person did while the job was running. */
    public function test_qa02_auto_approve_does_not_overwrite_a_reject_made_during_the_bos_read(): void
    {
        $c = $this->customer();
        CustomerBosCode::create(['customer_id' => $c->id, 'bos_cust_no' => 'C1', 'confirmed_at' => now()]);
        $r = $this->request(['customer_id' => $c->id, 'pcs_claimed' => 12]);
        DB::connection('erp')->table('net_delivered')->insert(['dr_no' => $r->dr_no, 'dr_cust_no' => 'C1', 'dr_item_code' => '1', 'dr_ret_pcs' => 12, 'dr_ret_amount' => '105.60', 'dr_received_date' => '2026-12-18']);

        // an admin rejects the request at the moment the job reads BOS (the job's slowest step, about 1.3 s over the network)
        $done = false;
        DB::connection('erp')->listen(function (QueryExecuted $q) use ($r, &$done) {
            if (! $done && str_contains($q->sql, 'net_delivered')) {
                $done = true;
                DB::table('voucher_requests')->where('id', $r->id)->update(['stage' => 'rejected', 'remarks' => 'Spam']);
            }
        });

        app()->call([new CheckDrInErp, 'handle']);

        $this->assertSame('rejected', $r->fresh()->stage, 'The job approved a request an admin had just rejected.');
    }

    /** QA-03 (High): a DR that already has a voucher (old sheet or RA) cannot be filed and approved again. */
    public function test_qa03_a_dr_that_already_has_a_voucher_is_refused_at_filing(): void
    {
        $old = $this->request(['stage' => 'issued', 'source' => 'import', 'customer_dr' => null, 'dr_no' => 'MADBDR0000004902']);
        Voucher::create(['request_id' => $old->id, 'customer_id' => $old->customer_id, 'dr_no' => 'MADBDR0000004902', 'code' => 'MAD004902', 'amount' => '5.00', 'status' => 'active']);
        $as = $this->staff('account_specialist');
        $c = $this->customer();

        $this->actingCustomer($c)->postJson('/api/my/requests', $this->filing(['dr_no' => 'MADBDR0000004902', 'account_specialist_id' => $as->id]))->assertStatus(422);
    }

    /** QA-04 (High): the same DR written with fewer leading zeros gives the same voucher code, so it is the same delivery. */
    public function test_qa04_the_same_dr_with_other_zero_padding_counts_as_already_filed(): void
    {
        $as = $this->staff('account_specialist');
        $c = $this->customer();

        $this->actingCustomer($c)->postJson('/api/my/requests', $this->filing(['dr_no' => 'MADBDR0000037690', 'order_reference' => 'CRS45500', 'account_specialist_id' => $as->id]))->assertCreated();
        $this->actingCustomer($c)->postJson('/api/my/requests', $this->filing(['dr_no' => 'MADBDR37690', 'order_reference' => 'CRS45501', 'account_specialist_id' => $as->id]))->assertStatus(422);
    }

    /** QA-05 (High): a customer claim cannot be approved while an RA request on the same DR is already approved (one delivery, one voucher). */
    public function test_qa05_a_claim_is_not_approved_when_the_ra_request_on_its_dr_is_already_approved(): void
    {
        $ra = $this->request(['source' => 'ra', 'customer_dr' => null, 'stage' => 'approved', 'amount_approved' => '52.80', 'approved_at' => now()]);
        $claim = $this->request(['dr_no' => $ra->dr_no, 'stage' => 'endorsed', 'endorsed_by' => $this->staff('account_specialist')->id, 'endorsed_at' => now()]);
        $log = $this->staff('logistics');

        $this->actingStaff($log)->postJson("/api/requests/{$claim->id}/review", ['action' => 'approve', 'amount' => '79.20']);
        app()->call([new CoverRaRequests, 'handle']);
        app()->call([new CreateShopifyVoucher, 'handle']);

        $stuck = VoucherRequest::whereIn('id', [$ra->id, $claim->id])->where('stage', 'approved')->doesntExist();
        $this->assertTrue($stuck, 'One of the two stays "Approved" forever with no voucher and no error.');
    }

    /** QA-06 (High): an RA request was not filed by the customer: it cannot be sent to them to fix, and they cannot rewrite it. */
    public function test_qa06_an_ra_request_cannot_be_returned_to_the_customer_and_rewritten(): void
    {
        $as = $this->staff('account_specialist');
        $c = $this->customer();
        $ra = $this->request(['source' => 'ra', 'customer_dr' => null, 'customer_id' => $c->id, 'account_specialist_id' => $as->id, 'pcs_claimed' => 6]);

        $this->actingStaff($as)->postJson("/api/requests/{$ra->id}/review", ['action' => 'return', 'reason' => 'attachment', 'remarks' => 'x']);
        $this->actingCustomer($c)->postJson("/api/my/requests/{$ra->id}/fix", $this->filing(['pcs_claimed' => 60, 'account_specialist_id' => $as->id]));

        $this->assertSame(6, $ra->fresh()->pcs_claimed, 'The customer changed an RA request from 6 to 60 pcs.');
    }

    /** QA-07 (Medium): an imported request is never vouchered by Vouchify, so it cannot be fixed into the approval path either. */
    public function test_qa07_an_imported_request_cannot_be_fixed_into_a_dead_end(): void
    {
        $admin = $this->staff('admin');
        $r = $this->request(['source' => 'import', 'customer_dr' => null, 'stage' => 'returned']);

        $res = $this->actingStaff($admin)->postJson("/api/requests/{$r->id}/fix", [...$this->filing(), 'customer_id' => $r->customer_id, 'dr_no' => $r->dr_no]);

        $this->assertNotSame(200, $res->status(), 'An imported request was fixed; once approved it would wait for a voucher that is never made.');
    }

    /** QA-08 (Medium): staff filing names a real, active account specialist, as customer filing already does. */
    public function test_qa08_staff_filing_requires_an_active_endorser_as_specialist(): void
    {
        $as = $this->staff('account_specialist');
        $log = $this->staff('logistics');
        $c = $this->customer();

        $this->actingStaff($as)->postJson('/api/requests', [...$this->filing(['account_specialist_id' => $log->id]), 'customer_id' => $c->id])->assertStatus(422);
        $this->actingStaff($as)->postJson('/api/requests', [...$this->filing(['account_specialist_id' => null]), 'customer_id' => $c->id])->assertStatus(422);
    }

    /** QA-09 (Medium): sign-in is limited per IP too, so one machine cannot try one password on every account. */
    public function test_qa09_password_spraying_from_one_ip_is_throttled(): void
    {
        $this->get('/login');
        $codes = [];
        for ($i = 0; $i < 30; $i++) {
            $codes[] = $this->postJson('/login', ['email' => "spray{$i}@example.com", 'password' => 'Winter2026!'])->status();
        }

        $this->assertContains(429, $codes, '30 accounts tried from one IP and none was throttled.');
    }

    /** QA-10 (Low): pages carry an anti-framing header (clickjacking). */
    public function test_qa10_pages_cannot_be_framed(): void
    {
        $h = $this->get('/login')->headers;

        $this->assertTrue($h->has('X-Frame-Options') || str_contains((string) $h->get('Content-Security-Policy'), 'frame-ancestors'));
    }

    // ---------------------------------------------------------------- guards: these pass today

    public function test_qa31_a_value_sent_as_a_list_in_the_address_is_ignored(): void
    {
        $junk = '?'.implode('&', array_map(fn ($k) => $k.'[]=1', ['q', 'stage', 'sort', 'dir', 'page', 'per', 'days', 'view', 'customers', 'kind', 'who', 'period', 'system', 'status', 'codes', 'show', 'ready', 'used']));
        $uris = collect(Route::getRoutes())->filter(fn ($r) => in_array('GET', $r->methods(), true) && str_starts_with($r->uri(), 'api/') && ! str_contains($r->uri(), '{'))->map(fn ($r) => $r->uri());
        [$mine, $staff] = $uris->partition(fn ($u) => str_starts_with($u, 'api/my/'));
        $this->assertGreaterThan(10, $staff->count());
        $this->assertGreaterThan(3, $mine->count());

        $this->actingStaff($this->staff('admin'));
        $staff->each(fn ($uri) => $this->assertSame(200, $this->getJson('/'.$uri.$junk)->status(), $uri));
        $this->actingCustomer($this->customer());
        $mine->each(fn ($uri) => $this->assertSame(200, $this->getJson('/'.$uri.$junk)->status(), $uri));
    }

    public function test_guard_the_endorser_cannot_approve(): void
    {
        $admin = $this->staff('admin');
        $r = $this->request(['stage' => 'endorsed', 'endorsed_by' => $admin->id, 'endorsed_at' => now()]);

        $this->actingStaff($admin)->postJson("/api/requests/{$r->id}/review", ['action' => 'approve', 'amount' => '10'])->assertForbidden();
    }

    public function test_guard_a_customer_cannot_read_or_change_another_customers_request(): void
    {
        $as = $this->staff('account_specialist');
        $a = $this->customer();
        $b = $this->customer();
        $r = $this->request(['customer_id' => $b->id, 'stage' => 'returned', 'account_specialist_id' => $as->id]);

        $this->actingCustomer($a)->getJson("/api/my/requests/{$r->id}")->assertNotFound();
        $this->actingCustomer($a)->postJson("/api/my/requests/{$r->id}/fix", $this->filing(['account_specialist_id' => $as->id]))->assertNotFound();
    }

    public function test_guard_extra_fields_in_a_customer_filing_are_ignored(): void
    {
        $as = $this->staff('account_specialist');
        $a = $this->customer();
        $b = $this->customer();

        $id = $this->actingCustomer($a)->postJson('/api/my/requests', [...$this->filing(['account_specialist_id' => $as->id]), 'customer_id' => $b->id, 'stage' => 'approved', 'amount_approved' => '999', 'source' => 'ra'])
            ->assertCreated()->json('request.id');

        $r = VoucherRequest::find($id);
        $this->assertSame([$a->id, 'filed', null, 'customer'], [$r->customer_id, $r->stage, $r->amount_approved, $r->source]);
    }

    public function test_guard_an_account_specialist_cannot_see_another_specialists_request(): void
    {
        $as1 = $this->staff('account_specialist');
        $as2 = $this->staff('account_specialist');
        $r = $this->request(['account_specialist_id' => $as1->id]);

        $this->actingStaff($as2)->getJson("/api/requests/{$r->id}")->assertNotFound();
        $this->actingStaff($as2)->postJson("/api/requests/{$r->id}/review", ['action' => 'endorse'])->assertNotFound();
    }

    public function test_guard_an_approved_request_is_not_rejected_while_its_voucher_may_be_on_the_way(): void
    {
        $admin = $this->staff('admin');
        $r = $this->request(['stage' => 'approved', 'amount_approved' => '5.00']);

        $this->actingStaff($admin)->postJson("/api/requests/{$r->id}/review", ['action' => 'reject', 'remarks' => 'x', 'from' => 'approved'])->assertStatus(409);
    }

    public function test_guard_bad_amounts_are_refused(): void
    {
        $admin = $this->staff('admin');
        foreach (['-5', '0', '1e3', '12.345', '0x10', '10000000000'] as $amount) {
            $r = $this->request(['stage' => 'endorsed', 'endorsed_by' => $this->staff('account_specialist')->id, 'endorsed_at' => now()]);
            $this->actingStaff($admin)->postJson("/api/requests/{$r->id}/review", ['action' => 'approve', 'amount' => $amount])->assertStatus(422);
        }
    }
}
