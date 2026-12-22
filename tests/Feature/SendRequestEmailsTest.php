<?php

namespace Tests\Feature;

use App\Jobs\SendRequestEmails;
use App\Mail\RequestMail;
use App\Models\Customer;
use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\Voucher;
use App\Models\VoucherRequest;
use Database\Seeders\IssueTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Tests never send mail: Mail::fake, and a failure is made by a mailer that throws. */
class SendRequestEmailsTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IssueTypeSeeder::class);
        Carbon::setTestNow('2026-12-21 09:00:00');
        $this->customer = Customer::create(['email' => 'maria@example.com', 'name' => 'Maria Santos']);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function request(string $stage = 'filed', string $source = 'customer', string $dr = 'MADBDR0000004902'): VoucherRequest
    {
        return VoucherRequest::create([
            'ticket_no' => 'RTV-1-'.substr($dr, -6), 'customer_id' => $this->customer->id, 'dr_no' => $dr, 'customer_dr' => $source === 'customer' ? $dr : null,
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-18', 'pcs_claimed' => 12, 'source' => $source, 'stage' => $stage,
            'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'),
        ]);
    }

    private function run_(): void
    {
        app()->call([new SendRequestEmails, 'handle']);
    }

    private function voucher(VoucherRequest $req): int
    {
        return Voucher::create(['request_id' => $req->id, 'customer_id' => $this->customer->id, 'dr_no' => $req->dr_no, 'code' => 'MAD004902',
            'amount' => '1234.00', 'status' => 'active'])->id;
    }

    public function test_each_of_the_four_events_sends_its_email_to_the_customer(): void
    {
        $filed = $this->request();
        RequestEvent::record($filed->id, 'filed', 'staff', 1, null, 'filed');
        $ret = $this->request('returned', dr: 'MADBDR0000000002');
        RequestEvent::record($ret->id, 'returned', 'staff', 1, 'filed', 'returned', 'The photo is blurred.');
        $rej = $this->request('rejected', dr: 'MADBDR0000000003');
        RequestEvent::record($rej->id, 'rejected', 'staff', 1, 'filed', 'rejected', 'Not your DR.');
        $iss = $this->request('issued', dr: 'MADBDR0000000004');
        $this->voucher($iss);
        RequestEvent::record($iss->id, 'code_created', 'system', null, 'approved', 'issued');

        $this->run_();

        foreach (['received', 'returned', 'rejected', 'voucher'] as $kind) {
            Mail::assertSent(RequestMail::class, fn ($m) => $m->kind === $kind && $m->hasTo('maria@example.com'));
        }
        Mail::assertSent(RequestMail::class, 4);
        $this->assertSame(4, DB::table('request_emails')->whereNotNull('sent_at')->count());
        $this->assertSame(4, RequestEvent::where('action', 'emailed')->count());
    }

    public function test_a_sent_mail_is_one_api_log_row(): void
    {
        $req = $this->request();
        RequestEvent::record($req->id, 'filed', 'staff', 1);

        $this->run_();

        $log = DB::table('api_logs')->sole();
        $this->assertSame(['email', 'Send received email', 1, $req->id, 'SMTP · received'], [$log->system, $log->call, $log->ok, $log->request_id, $log->endpoint]);
        $this->assertSame('{"to":"maria@example.com","kind":"received"}', $log->request);
    }

    public function test_the_email_says_what_the_customer_needs_and_never_bos(): void
    {
        $req = $this->request('issued');
        $this->voucher($req);
        $data = ['name' => 'Maria', 'ticket' => 'RTV-1-4902', 'dr' => 'MADBDR0000004902', 'pcs' => 12, 'issue' => 'Broken eggs', 'note' => 'The photo is blurred.', 'code' => 'MAD004902', 'amount' => '1234.00'];

        $voucher = (new RequestMail('voucher', $data))->render();
        $this->assertStringContainsString('MAD004902', $voucher);
        $this->assertStringContainsString('1,234.00', $voucher);

        $this->assertStringContainsString('The photo is blurred.', (new RequestMail('returned', $data))->render());
        $this->assertStringContainsString('Reply to this email', (new RequestMail('rejected', $data))->render());
        $this->assertStringContainsString('12 pcs', (new RequestMail('received', $data))->render());

        foreach (RequestMail::KINDS as $kind) {
            $this->assertDoesNotMatchRegularExpression('/\b(BOS|ERP)\b/i', (new RequestMail($kind, $data))->render());
        }
    }

    public function test_the_voucher_email_stamps_emailed_at_and_a_second_run_sends_nothing(): void
    {
        $req = $this->request('issued');
        $vid = $this->voucher($req);
        RequestEvent::record($req->id, 'code_created', 'system', null, 'approved', 'issued');

        $this->run_();
        $this->run_();

        Mail::assertSent(RequestMail::class, 1);
        $this->assertNotNull(Voucher::find($vid)->emailed_at);
    }

    public function test_other_events_send_nothing(): void
    {
        $req = $this->request();
        foreach (['endorsed', 'approved', 'sent_back', 'fixed', 'erp_checked', 'code_failed', 'reopened'] as $action) {
            RequestEvent::record($req->id, $action, 'staff', 1);
        }

        $this->run_();

        Mail::assertNothingSent();
    }

    public function test_imports_and_ra_requests_are_not_mailed_as_filed(): void
    {
        $import = $this->request(source: 'import', dr: 'MADBDR0000000005');
        RequestEvent::record($import->id, 'filed', 'system');
        $ra = $this->request(source: 'ra', dr: 'MADBDR0000000006');
        RequestEvent::record($ra->id, 'filed', 'system');

        $this->run_();

        Mail::assertNothingSent();
    }

    public function test_old_events_are_never_mailed(): void
    {
        $req = $this->request();
        RequestEvent::record($req->id, 'filed', 'staff', 1);
        Carbon::setTestNow('2026-12-24 09:00:00');

        $this->run_();

        Mail::assertNothingSent();
    }

    public function test_a_failed_send_is_kept_retried_after_15_minutes_and_stops_after_5_attempts(): void
    {
        $req = $this->request();
        RequestEvent::record($req->id, 'filed', 'staff', 1);
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP said no (Connection: smtp, host: secret)'));

        $this->run_();
        $row = DB::table('request_emails')->first();
        $this->assertSame([1, null], [$row->attempts, $row->sent_at]);
        $this->assertStringContainsString('SMTP said no', $row->error);
        $this->assertStringNotContainsString('secret', $row->error);
        $this->assertSame(0, RequestEvent::where('action', 'emailed')->count());
        $log = DB::table('api_logs')->sole(); // slice 24a: failed, the class only (the message can name a host)
        $this->assertSame(['email', 'Send received email', 0, $req->id, '{"error":"RuntimeException"}'], [$log->system, $log->call, $log->ok, $log->request_id, $log->response]);

        $this->run_(); // too soon
        $this->assertSame(1, DB::table('request_emails')->first()->attempts);

        for ($n = 0; $n < 5; $n++) { // 5 more passes, 16 minutes apart: the 5th attempt is the last
            Carbon::setTestNow(now()->addMinutes(16));
            $this->run_();
        }
        $this->assertSame(5, DB::table('request_emails')->first()->attempts);
    }

    public function test_a_failed_send_that_works_later_is_stamped(): void
    {
        $req = $this->request();
        RequestEvent::record($req->id, 'filed', 'staff', 1);
        DB::table('request_emails')->insert(['event_id' => RequestEvent::first()->id, 'attempts' => 1, 'error' => 'old', 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);

        $this->run_();

        Mail::assertSent(RequestMail::class, 1);
        $row = DB::table('request_emails')->first();
        $this->assertSame([2, null], [$row->attempts, $row->error]);
        $this->assertNotNull($row->sent_at);
    }

    public function test_a_voucher_event_without_a_code_waits(): void
    {
        $req = $this->request('issued');
        RequestEvent::record($req->id, 'code_created', 'system');

        $this->run_();

        Mail::assertNothingSent();
        $this->assertSame(1, DB::table('request_emails')->first()->attempts);
    }

    public function test_a_run_sends_at_most_ten(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            RequestEvent::record($this->request(dr: 'MADBDR'.str_pad((string) $i, 10, '0', STR_PAD_LEFT))->id, 'filed', 'staff', 1);
        }

        $this->run_();

        Mail::assertSent(RequestMail::class, 10);
    }

    public function test_query_counts(): void
    {
        $this->assertMaxQueries(1, fn () => $this->run_());

        $filed = $this->request();
        RequestEvent::record($filed->id, 'filed', 'staff', 1);
        $iss = $this->request('issued', dr: 'MADBDR0000000004');
        $this->voucher($iss);
        RequestEvent::record($iss->id, 'code_created', 'system');

        // 1 find, 1 cold issue-type list (cached afterwards), received: write + event, voucher: write + voucher update + event,
        // and 1 api_logs row per mail (slice 24a)
        $this->assertMaxQueries(9, fn () => $this->run_());
    }
}
