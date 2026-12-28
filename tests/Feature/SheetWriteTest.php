<?php

namespace Tests\Feature;

use App\Jobs\CheckDrInErp;
use App\Jobs\CreateShopifyVoucher;
use App\Jobs\SendRequestEmails;
use App\Jobs\SyncSheetRequests;
use App\Mail\RequestMail;
use App\Models\Customer;
use App\Models\CustomerBosCode;
use App\Models\IssueType;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SyncRun;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherRequest;
use App\Support\SettingRules;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The two-way sheet sync (docs/pilot.md) against a pretend sheet that keeps what is written to it. No call leaves the machine. */
class SheetWriteTest extends TestCase
{
    use RefreshDatabase;

    private const HEAD = ['ticket_number', 'submission_date', 'email', 'name', 'customer_id', 'type_of_concern', 'si_number', 'si_date', 'account_specialist',
        'total_egg_in_pcs', 'checker_status', 'approval_status', 'endorsement_date', 'approval_date', 'approver_email', 'approved_amount', 'voucher_code',
        'discount_codeid', 'discount_created_at', 'activation_date', 'rtm_remarks', 'qty', 'order_reference', 'remarks'];

    /** @var list<list<string>> */
    private array $rows = [];

    private int $status = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class, SettingSeeder::class]);
        foreach ([1, 2, 3, 4] as $n) {
            $this->rows[] = array_values(array_replace(array_fill_keys(self::HEAD, ''), ['ticket_number' => "RTV-{$n}", 'submission_date' => "2026-12-01 {$n}:00:00",
                'email' => 'a@x.com', 'name' => 'A', 'type_of_concern' => 'RETURNED BREAKAGES', 'si_number' => "VICBDR000000000{$n}", 'si_date' => '12/1/2026',
                'account_specialist' => 'as@x.com', 'total_egg_in_pcs' => '10', 'checker_status' => 'Pending', 'approval_status' => 'Pending', 'voucher_code' => "VIC00000{$n}"]));
        }
        config(['sheets.id' => 'abc', 'sheets.tab' => 'Claims', 'sheets.key_file' => $this->fakeKey()]);
        Mail::fake();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok']),
            'sheets.googleapis.com/*' => fn (Request $r) => $r->method() === 'GET'
                ? Http::response(['values' => [self::HEAD, ...$this->rows]])
                : $this->accept($r),
        ]);
        foreach (['sheet_sync_on', 'sheet_two_way_on'] as $key) {
            Setting::find($key)->update(['value' => true]);
        }
        $this->run_(); // the four rows are copied: all filed
        SettingRules::forget();
        SettingRules::all(); // warm, as after `vouchify:warm-cache`
    }

    private function accept(Request $r)
    {
        if ($this->status !== 200) {
            return Http::response([], $this->status);
        }
        foreach ($r['data'] as $d) {
            preg_match('/^\'Claims\'!([A-Z])(\d+)$/', $d['range'], $m);
            $this->rows[$m[2] - 2][ord($m[1]) - 65] = $d['values'][0][0];
        }

        return Http::response([]);
    }

    private function run_(): void
    {
        app()->call([new SyncSheetRequests, 'handle']);
    }

    private function cell(int $n, string $column, ?string $value = null): string
    {
        $at = array_search($column, self::HEAD, true);

        return $value === null ? $this->rows[$n - 1][$at] : $this->rows[$n - 1][$at] = $value;
    }

    /** What an action in Vouchify leaves behind. */
    private function act(int $n, array $changes): VoucherRequest
    {
        $r = VoucherRequest::where('ticket_no', "RTV-{$n}")->firstOrFail();
        $r->forceFill([...$changes, 'sheet_state' => 'due'])->save();

        return $r;
    }

    private function request(int $n): VoucherRequest
    {
        return VoucherRequest::where('ticket_no', "RTV-{$n}")->firstOrFail();
    }

    private function writes(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'batchUpdate'))->count();
    }

    private function approve(int $n): VoucherRequest
    {
        $lg = User::factory()->create(['email' => 'lg@x.com']);
        $r = $this->act($n, ['stage' => 'issued', 'endorsed_at' => '2026-12-27 09:00:00', 'approved_by' => $lg->id, 'approved_at' => '2026-12-27 10:00:00', 'amount_approved' => '1200.75']);
        Voucher::create(['request_id' => $r->id, 'customer_id' => $r->customer_id, 'dr_no' => $r->dr_no, 'code' => "VIC00000{$n}", 'amount' => '1200.75',
            'shopify_discount_id' => 'gid://shopify/DiscountCodeNode/9', 'status' => 'active', 'issued_at' => '2026-12-27 10:00:47']);

        return $r;
    }

    public function test_nothing_is_written_while_the_two_way_switch_is_off(): void
    {
        Setting::find('sheet_two_way_on')->update(['value' => false]);
        $this->act(1, ['stage' => 'endorsed', 'endorsed_at' => now()]);

        $this->run_();

        $this->assertSame(0, $this->writes());
        $this->assertSame('due', $this->request(1)->sheet_state);
    }

    public function test_a_status_is_written_once_and_is_not_read_back_as_a_change(): void
    {
        $this->act(1, ['stage' => 'endorsed', 'endorsed_at' => '2026-12-27 09:05:00']);

        $this->run_();

        $this->assertSame(['Endorse', 'Pending', '12/27/2026 9:05:00'], [$this->cell(1, 'checker_status'), $this->cell(1, 'approval_status'), $this->cell(1, 'endorsement_date')]);
        $this->assertSame('sent', $this->request(1)->sheet_state);
        $this->assertSame(1, SyncRun::where('type', 'sheet_write')->where('status', 'done')->count());

        $before = [$this->writes(), SyncRun::count()];
        $this->run_();
        $this->assertSame($before, [$this->writes(), SyncRun::count()]);
    }

    public function test_an_approval_waits_for_its_voucher_then_writes_every_cell_of_it(): void
    {
        $this->act(1, ['stage' => 'approved', 'amount_approved' => '1200.75']);
        $this->run_();
        $this->assertSame(['Endorse', 'Pending', ''], [$this->cell(1, 'checker_status'), $this->cell(1, 'approval_status'), $this->cell(1, 'discount_codeid')]);
        $this->assertSame('due', $this->request(1)->sheet_state);

        $this->approve(1);
        $this->run_();

        $this->assertSame(['Approved', '2026-12-27 10:00:00', 'lg@x.com', '1200.75', 'VIC000001', 'gid://shopify/DiscountCodeNode/9', '12/27/2026 10:00:47', '12/27/2026 10:00:47'],
            array_map(fn ($c) => $this->cell(1, $c), ['approval_status', 'approval_date', 'approver_email', 'approved_amount', 'voucher_code', 'discount_codeid', 'discount_created_at', 'activation_date']));
        $this->assertSame('sent', $this->request(1)->sheet_state);
        // text goes in as it is, never as a formula; dates and money are read by the sheet
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'batchUpdate') && $r['valueInputOption'] === 'RAW'
            && collect($r['data'])->contains(fn ($d) => $d['values'][0][0] === 'Approved'));
    }

    public function test_return_send_back_and_reject_are_written_in_the_old_words(): void
    {
        $this->act(1, ['stage' => 'returned', 'remarks' => '=Wrong DR']);
        $this->act(2, ['stage' => 'filed', 'remarks' => 'Check the count']);
        $this->act(3, ['stage' => 'rejected', 'remarks' => 'Not ours']);

        $this->run_();

        $this->assertSame(['Return To Maker', 'Pending', '=Wrong DR'], [$this->cell(1, 'checker_status'), $this->cell(1, 'approval_status'), $this->cell(1, 'rtm_remarks')]);
        // Logistics' reason has its own column
        $this->assertSame(['Pending', 'Return to Maker', '', 'Check the count'], array_map(fn ($c) => $this->cell(2, $c), ['checker_status', 'approval_status', 'rtm_remarks', 'remarks']));
        $this->assertSame(['Pending', 'Disapproved', '', 'Not ours'], array_map(fn ($c) => $this->cell(3, $c), ['checker_status', 'approval_status', 'rtm_remarks', 'remarks']));
        $this->assertSame('', $this->cell(1, 'remarks'));
    }

    public function test_logistics_reason_stays_through_a_return_and_goes_when_reopened(): void
    {
        $this->act(1, ['stage' => 'filed', 'remarks' => 'Check the count']);
        $this->act(2, ['stage' => 'rejected', 'remarks' => 'Not ours']);
        $this->run_();

        $this->act(1, ['stage' => 'returned', 'remarks' => 'Duplicate SI Number']);
        $this->act(2, ['stage' => 'filed', 'remarks' => null]);
        $this->run_();
        $this->assertSame(['Duplicate SI Number', 'Check the count'], [$this->cell(1, 'rtm_remarks'), $this->cell(1, 'remarks')]);
        $this->assertSame(['Pending', ''], [$this->cell(2, 'approval_status'), $this->cell(2, 'remarks')]);

        $this->cell(2, 'qty', '12'); // the old app edits it: still not read as sent back
        $this->run_();
        $this->assertSame(['filed', null], [$this->request(2)->stage, $this->request(2)->remarks]);
    }

    public function test_both_apps_moved_it_and_vouchify_wins(): void
    {
        $this->act(1, ['stage' => 'endorsed', 'endorsed_at' => now()]);
        $this->cell(1, 'checker_status', 'Return To Maker');
        $this->cell(1, 'qty', '12');

        $this->run_();

        $this->assertSame('endorsed', $this->request(1)->stage);
        $this->assertSame('Endorse', $this->cell(1, 'checker_status'));
        $this->assertSame('12', $this->cell(1, 'qty'));
    }

    public function test_an_approval_made_in_the_old_app_wins_over_an_unwritten_action(): void
    {
        $this->act(1, ['stage' => 'endorsed', 'endorsed_at' => now()]);
        foreach (['checker_status' => 'Endorse', 'approval_status' => 'Approved', 'approved_amount' => '50.00', 'discount_codeid' => 'gid://shopify/DiscountCodeNode/5'] as $c => $v) {
            $this->cell(1, $c, $v);
        }

        $this->run_();

        $this->assertSame(['issued', null], [$this->request(1)->stage, $this->request(1)->sheet_state]);
        $this->assertSame(0, $this->writes());
    }

    public function test_an_old_app_move_clears_the_mark_and_a_stale_copy_is_written_over(): void
    {
        $this->act(1, ['stage' => 'endorsed', 'endorsed_at' => now()]);
        $this->act(2, ['stage' => 'endorsed', 'endorsed_at' => now()]);
        $this->run_();

        $this->cell(1, 'checker_status', 'Return To Maker'); // the old app moves it
        $this->cell(2, 'checker_status', 'Pending'); // AppSheet saves a copy from before our write
        $this->run_();

        $this->assertSame(['returned', null], [$this->request(1)->stage, $this->request(1)->sheet_state]);
        $this->assertSame(['endorsed', 'sent'], [$this->request(2)->stage, $this->request(2)->sheet_state]);
        $this->assertSame(['Return To Maker', 'Endorse'], [$this->cell(1, 'checker_status'), $this->cell(2, 'checker_status')]);
    }

    public function test_a_refused_write_is_one_failed_run_and_is_tried_again(): void
    {
        $this->act(1, ['stage' => 'endorsed', 'endorsed_at' => now()]);
        $this->status = 403;

        $this->run_();

        $run = SyncRun::where('type', 'sheet_write')->sole();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('editor', $run->error);
        $this->assertSame('due', $this->request(1)->sheet_state);

        $this->status = 200;
        $this->run_();
        $this->assertSame('sent', $this->request(1)->sheet_state);
    }

    public function test_the_preview_shows_the_change_and_sends_nothing(): void
    {
        $this->act(1, ['stage' => 'returned', 'remarks' => 'Wrong DR']);

        $this->artisan('vouchify:preview-sheet-writes')->expectsOutputToContain('Return To Maker')->assertSuccessful();

        $this->assertSame(0, $this->writes());
        $this->assertSame('due', $this->request(1)->sheet_state);
    }

    private function acting(User $user): static
    {
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    /** The account specialist the sheet names, now active. */
    private function specialist(): User
    {
        $user = User::where('email', 'as@x.com')->firstOrFail();
        $user->forceFill(['is_active' => true])->save();
        Role::cached($user->role_id);

        return $user;
    }

    private function logistics(): User
    {
        $user = User::factory()->create(['role_id' => Role::where('code', 'logistics')->value('id')]);
        Role::cached($user->role_id);

        return $user;
    }

    private function review(User $user, int $n, array $body)
    {
        $acting = $this->acting($user);
        $id = $this->request($n)->id;

        return $this->assertMaxQueries(3, fn () => $acting->postJson("/api/requests/{$id}/review", $body));
    }

    public function test_google_form_requests_are_view_only_until_both_switches_are_on(): void
    {
        $as = $this->specialist();
        Setting::find('sheet_two_way_on')->update(['value' => false]);
        SettingRules::forget();
        SettingRules::all();

        $this->review($as, 1, ['action' => 'endorse'])->assertStatus(409);
        $this->acting($as)->getJson('/api/requests/'.$this->request(1)->id)->assertOk()->assertJsonPath('request.view_only', true)->assertJsonPath('request.actions', []);
        $this->assertNull(VoucherRequest::needingQuery($as)->first());
        $this->assertNull($this->request(1)->sheet_state);
    }

    public function test_staff_review_a_google_form_request_here_and_the_old_app_shows_it(): void
    {
        $as = $this->specialist();
        $lg = $this->logistics();
        $this->assertSame(4, VoucherRequest::needingQuery($as)->count());
        $this->acting($as)->getJson('/api/requests/'.$this->request(1)->id)->assertOk()->assertJsonPath('request.view_only', false)->assertJsonPath('request.actions', ['endorse', 'return', 'edit']);

        $this->review($as, 1, ['action' => 'endorse'])->assertOk();
        $this->run_();
        $this->assertSame(['Endorse', 'Pending'], [$this->cell(1, 'checker_status'), $this->cell(1, 'approval_status')]);

        $this->review($lg, 1, ['action' => 'send_back', 'remarks' => 'Count again'])->assertOk();
        $this->run_();
        $this->assertSame(['Pending', 'Return to Maker', 'Count again'], [$this->cell(1, 'checker_status'), $this->cell(1, 'approval_status'), $this->cell(1, 'remarks')]);
        $this->assertSame('filed', $this->request(1)->stage);

        $this->review($as, 1, ['action' => 'endorse'])->assertOk();
        $this->review($lg, 1, ['action' => 'approve', 'amount' => '99.50', 'confirmed' => true])->assertOk();
        $this->run_();
        // approved here, but not written as approved: its voucher does not exist yet
        $this->assertSame(['Endorse', 'Pending', 'due'], [$this->cell(1, 'checker_status'), $this->cell(1, 'approval_status'), $this->request(1)->sheet_state]);
    }

    public function test_a_return_made_here_tells_the_customer_to_file_again(): void
    {
        config(['sheets.form_url' => 'https://forms.example/claim']);
        $as = $this->specialist();
        $this->review($as, 1, ['action' => 'endorse'])->assertOk();
        $this->review($this->logistics(), 1, ['action' => 'send_back', 'remarks' => 'Same DR twice'])->assertOk();
        $this->review($as, 1, ['action' => 'return', 'reason' => 'attachment', 'remarks' => 'No photo'])->assertOk();

        app()->call([new SendRequestEmails, 'handle']);

        Mail::assertSent(RequestMail::class, 1);
        Mail::assertSent(RequestMail::class, fn (RequestMail $m) => $m->kind === 'returned' && $m->envelope()->subject === 'Please file your request again'
            && str_contains($m->render(), 'https://forms.example/claim') && str_contains($m->render(), 'Incorrect Attachments: No photo'));
    }

    public function test_a_disapproval_made_here_is_mailed_and_one_from_the_old_app_is_not(): void
    {
        $this->review($this->specialist(), 1, ['action' => 'endorse'])->assertOk();
        $this->review($this->logistics(), 1, ['action' => 'reject', 'from' => 'endorsed', 'remarks' => 'Not on the delivery'])->assertOk();
        $this->cell(2, 'approval_status', 'Disapproved');
        $this->run_();

        app()->call([new SendRequestEmails, 'handle']);

        Mail::assertSent(RequestMail::class, 1);
        Mail::assertSent(RequestMail::class, fn (RequestMail $m) => $m->kind === 'rejected' && str_contains($m->render(), 'Not on the delivery'));
    }

    public function test_a_return_made_in_the_old_app_mails_nobody(): void
    {
        $this->review($this->specialist(), 1, ['action' => 'endorse'])->assertOk();
        $this->run_();
        $this->cell(1, 'checker_status', 'Return To Maker');

        $this->run_();
        app()->call([new SendRequestEmails, 'handle']);

        $this->assertSame('returned', $this->request(1)->stage);
        Mail::assertNothingSent();
    }

    /** A pretend Shopify that has no code yet and knows the sheet's customer. */
    private function fakeShopify(): void
    {
        config(['services.shopify' => ['shop' => 'test-shop', 'client_id' => 'id', 'client_secret' => 'secret', 'api_version' => '2026-10']]);
        Http::fake(['test-shop.myshopify.com/*' => function (Request $r) {
            $q = $r->data()['query'] ?? null;

            return Http::response($q === null ? ['access_token' => 'shop-tok'] : ['data' => match (true) {
                str_contains($q, 'codeDiscountNodeByCode') => ['codeDiscountNodeByCode' => null],
                str_contains($q, 'customers(') => ['customers' => ['nodes' => [['id' => 'gid://shopify/Customer/777', 'email' => 'a@x.com']]]],
                default => ['discountCodeBasicCreate' => ['codeDiscountNode' => ['id' => 'gid://shopify/DiscountCodeNode/55'], 'userErrors' => []]],
            }]);
        }]);
    }

    /** A claim filed in Vouchify, through the staff form. */
    private function file(User $by, int $customerId, int $dr)
    {
        $acting = $this->acting($by);

        return $acting->postJson('/api/requests', ['customer_id' => $customerId, 'order_reference' => 'CRS45500', 'dr_no' => "VICBDR000000000{$dr}",
            'dr_date' => '2026-12-01', 'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'), 'pcs_claimed' => 10, 'account_specialist_id' => $this->specialist()->id]);
    }

    public function test_a_google_form_request_is_checked_in_bos_but_never_approved_by_the_system(): void
    {
        $this->bos(1, 10);
        CustomerBosCode::create(['customer_id' => $this->request(1)->customer_id, 'bos_cust_no' => 'C1', 'confirmed_at' => now()]);

        (new CheckDrInErp)->handle();

        $r = $this->request(1);
        $this->assertSame(['ok', '99.50', 'filed'], [$r->erp_status, $r->amount_computed, $r->stage]);
    }

    public function test_one_approved_here_gets_the_voucher_of_its_sheet_row_and_the_customer_is_mailed(): void
    {
        $this->fakeShopify();
        $this->review($this->specialist(), 1, ['action' => 'endorse'])->assertOk();
        $this->review($this->logistics(), 1, ['action' => 'approve', 'amount' => '99.50', 'confirmed' => true])->assertOk();

        app()->call([new CreateShopifyVoucher, 'handle']);
        $this->run_();
        app()->call([new SendRequestEmails, 'handle']);

        $v = Voucher::where('request_id', $this->request(1)->id)->sole();
        $this->assertSame(['VIC000001', 'active', 'issued', 'sent'], [$v->code, $v->status, $this->request(1)->stage, $this->request(1)->sheet_state]);
        $this->assertSame(['Approved', '99.50', 'gid://shopify/DiscountCodeNode/55'], [$this->cell(1, 'approval_status'), $this->cell(1, 'approved_amount'), $this->cell(1, 'discount_codeid')]);
        Mail::assertSent(RequestMail::class, fn (RequestMail $m) => $m->kind === 'voucher' && $m->d['code'] === 'VIC000001');
    }

    public function test_the_old_apps_own_approval_takes_the_place_of_a_voucher_still_waiting_here(): void
    {
        $r = $this->act(1, ['stage' => 'approved', 'amount_approved' => '99.50']);
        Voucher::create(['request_id' => $r->id, 'customer_id' => $r->customer_id, 'dr_no' => $r->dr_no, 'code' => 'VIC000001', 'amount' => '99.50', 'status' => 'failed']);
        foreach (['checker_status' => 'Endorse', 'approval_status' => 'Approved', 'approved_amount' => '99.50', 'discount_codeid' => 'gid://shopify/DiscountCodeNode/8'] as $c => $value) {
            $this->cell(1, $c, $value);
        }

        $this->run_();

        $v = Voucher::where('request_id', $r->id)->sole();
        $this->assertSame(['active', 'gid://shopify/DiscountCodeNode/8', 'issued', null], [$v->status, $v->shopify_discount_id, $this->request(1)->stage, $this->request(1)->sheet_state]);
    }

    public function test_a_form_request_for_a_delivery_claimed_here_is_returned_as_a_duplicate(): void
    {
        VoucherRequest::unguarded(fn () => VoucherRequest::create(['ticket_no' => 'RTV-45500-2', 'customer_id' => $this->request(2)->customer_id, 'dr_no' => 'VICBDR0000000002', 'dr_key' => 'VIC000002',
            'shopify_order_name' => 'CRS45500', 'dr_date' => '2026-12-01', 'issue_type_id' => $this->request(2)->issue_type_id, 'pcs_claimed' => 10, 'source' => 'customer', 'stage' => 'filed']));

        $this->run_();
        app()->call([new SendRequestEmails, 'handle']);

        $this->assertSame(['returned', 'Duplicate SI Number', 'sent'], [$this->request(2)->stage, $this->request(2)->remarks, $this->request(2)->sheet_state]);
        $this->assertSame(['Return To Maker', 'Duplicate SI Number'], [$this->cell(2, 'checker_status'), $this->cell(2, 'rtm_remarks')]);
        $this->assertSame('filed', $this->request(1)->stage);
        Mail::assertSent(RequestMail::class, fn (RequestMail $m) => $m->envelope()->subject === 'This delivery was already filed' && ! str_contains($m->render(), 'file it again'));
    }

    public function test_a_delivery_open_on_the_form_is_not_filed_twice_here(): void
    {
        $as = $this->specialist();
        $own = $this->request(1)->customer_id;
        $other = Customer::create(['name' => 'B', 'email' => 'b@x.com'])->id;

        $this->file($as, $own, 1)->assertStatus(422)->assertJsonPath('message', 'This delivery was already filed on the Google Form. Search Requests for its DR.');
        // another customer is not blocked by a claim nobody has checked, but is by one an account specialist passed
        $this->review($as, 2, ['action' => 'endorse'])->assertOk();
        $this->file($as, $other, 2)->assertStatus(422);
        $this->file($as, $other, 3)->assertStatus(201);
        $this->acting($as)->getJson('/api/requests/'.$this->request(3)->id)->assertOk()->assertJsonPath('request.same_dr.ticket', VoucherRequest::where('source', 'customer')->value('ticket_no'));

        Setting::find('sheet_two_way_on')->update(['value' => false]);
        SettingRules::forget();
        SettingRules::all();
        $this->file($as, $own, 1)->assertStatus(201);
    }

    private function bos(int $dr, int $pcs): void
    {
        Schema::connection('erp')->create('net_delivered', function (Blueprint $t) {
            foreach (['dr_no', 'dr_cust_no', 'dr_item_code', 'dr_ret_pcs', 'dr_ret_amount', 'dr_received_date'] as $c) {
                $t->string($c)->nullable();
            }
        });
        Schema::connection('bvap')->create('vw_items_dbase', function (Blueprint $t) {
            $t->string('i_bositemcode');
            $t->string('i_ebtitemdesc');
        });
        DB::connection('erp')->table('net_delivered')->insert(['dr_no' => "VICBDR000000000{$dr}", 'dr_cust_no' => 'C1', 'dr_item_code' => 'I1', 'dr_ret_pcs' => (string) $pcs, 'dr_ret_amount' => '99.50', 'dr_received_date' => '2026-12-01']);
    }

    private function edit(User $user, VoucherRequest $r, array $changes = [])
    {
        $acting = $this->acting($user);
        $body = [...['issue_type_id' => $r->issue_type_id, 'order_reference' => 'CRS45501', 'dr_date' => '2026-12-01', 'pcs_claimed' => 8], ...$changes];

        return $this->assertMaxQueries(3, fn () => $acting->postJson("/api/requests/{$r->id}/edit", $body));
    }

    public function test_the_specialists_edit_reaches_the_old_app_and_an_old_app_change_does_not_undo_it(): void
    {
        $as = $this->specialist();
        $under = IssueType::where('code', 'underweight')->value('id');

        $this->edit($this->logistics(), $this->request(1))->assertStatus(403);
        $this->edit($as, $this->request(1), ['pcs_claimed' => 0])->assertStatus(422);
        $this->edit($as, $this->request(1), ['issue_type_id' => $under, 'order_reference' => 'crs45501', 'dr_date' => '2026-11-30'])->assertOk();
        $this->cell(1, 'name', 'Somebody else'); // the old app touched the row before we wrote it

        $this->run_();

        $r = $this->request(1);
        $this->assertSame([8, $under, 'CRS45501', '2026-11-30', false, 'sent'], [$r->pcs_claimed, $r->issue_type_id, $r->shopify_order_name, $r->dr_date->toDateString(), (bool) $r->sheet_edited, $r->sheet_state]);
        $this->assertSame(['UNDERWEIGHT', 'CRS45501', '11/30/2026', '8', '8', 'RTV-1'],
            [$this->cell(1, 'type_of_concern'), $this->cell(1, 'order_reference'), $this->cell(1, 'si_date'), $this->cell(1, 'qty'), $this->cell(1, 'total_egg_in_pcs'), $this->cell(1, 'ticket_number')]);

        $writes = $this->writes();
        $this->run_(); // what we wrote is not read back as a change
        $this->assertSame([$writes, 8], [$this->writes(), $this->request(1)->pcs_claimed]);

        $this->review($as, 1, ['action' => 'endorse'])->assertOk();
        $this->edit($as, $this->request(1))->assertStatus(409); // it is Logistics' now
    }

    public function test_an_edited_claim_is_checked_in_bos_again_and_never_approved_by_the_system(): void
    {
        $as = $this->specialist();
        $this->bos(5, 8);
        $this->file($as, $this->request(1)->customer_id, 5)->assertStatus(201);
        $r = VoucherRequest::where('source', 'customer')->sole();
        CustomerBosCode::create(['customer_id' => $r->customer_id, 'bos_cust_no' => 'C1', 'confirmed_at' => now()]);
        (new CheckDrInErp)->handle();
        $this->assertSame('no_match', $r->fresh()->erp_status);

        $this->edit($as, $r)->assertOk(); // 10 becomes 8, what BOS says
        $this->assertSame(['pending', '0.00'], [$r->fresh()->erp_status, $r->fresh()->amount_computed]);
        (new CheckDrInErp)->handle();

        $r = $r->fresh();
        $this->assertSame(['ok', '99.50', 'filed', null, false], [$r->erp_status, $r->amount_computed, $r->stage, $r->sheet_state, (bool) $r->sheet_edited]);
        $this->assertStringContainsString('the claim was edited', DB::table('request_events')->where('request_id', $r->id)->where('action', 'erp_checked')->latest('id')->value('note'));

        // edited and endorsed within the minute: Logistics still gets BOS's answer
        $this->edit($as, $r, ['pcs_claimed' => 9])->assertOk();
        $this->acting($as)->postJson("/api/requests/{$r->id}/review", ['action' => 'endorse'])->assertOk();
        (new CheckDrInErp)->handle();
        $this->assertSame(['no_match', 'endorsed'], [$r->fresh()->erp_status, $r->fresh()->stage]);

        Setting::find('sheet_two_way_on')->update(['value' => false]);
        SettingRules::forget();
        SettingRules::all();
        $this->edit($as, $this->request(1))->assertStatus(409); // the form's are view only again
    }

    private function fakeKey(): string
    {
        $cnf = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf'; // Windows PHP cannot find its config by itself
        $opts = is_file($cnf) ? ['config' => $cnf] : [];
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048] + $opts), $pem, null, $opts);
        $path = tempnam(sys_get_temp_dir(), 'key');
        file_put_contents($path, json_encode(['client_email' => 'x@y.iam', 'private_key' => $pem]));

        return $path;
    }
}
