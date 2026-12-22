<?php

namespace Tests\Feature;

use App\Jobs\SendRequestEmails;
use App\Mail\RequestMail;
use App\Models\Customer;
use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\Role;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherRequest;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Slice 18b: POST /api/requests/{id}/resend queues a voucher email again; SendRequestEmails sends it. Mail::fake, never a real mailer. */
class ResendVoucherEmailTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class]);
        IssueType::cached();
        $this->customer = Customer::create(['email' => 'maria@example.com', 'name' => 'Maria Santos']);
        Mail::fake();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
        Role::cached($user->role_id);

        return $user;
    }

    private function acting(User $user): static
    {
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    /** An issued request with an active voucher. */
    private function issued(?User $specialist = null, string $source = 'customer', string $voucher = 'active', string $dr = 'MADBDR0000004902'): VoucherRequest
    {
        $r = VoucherRequest::create([
            'ticket_no' => 'RTV-1-'.substr($dr, -6), 'customer_id' => $this->customer->id, 'dr_no' => $dr, 'customer_dr' => $source === 'customer' ? $dr : null,
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-18', 'pcs_claimed' => 12, 'source' => $source, 'stage' => $voucher === 'used' ? 'used' : 'issued',
            'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'), 'account_specialist_id' => $specialist?->id,
        ]);
        Voucher::create(['request_id' => $r->id, 'customer_id' => $this->customer->id, 'dr_no' => $dr, 'code' => 'MAD'.substr($dr, -6),
            'amount' => '1234.00', 'status' => $voucher]);

        return $r;
    }

    private function resend(User $user, VoucherRequest $r, int $queries = 2)
    {
        $c = $this->acting($user);

        return $this->assertMaxQueries($queries, fn () => $c->postJson("/api/requests/{$r->id}/resend"));
    }

    private function job(): void
    {
        app()->call([new SendRequestEmails, 'handle']);
    }

    public function test_it_writes_one_event_in_2_queries_and_sends_nothing_itself(): void
    {
        $admin = $this->staff('admin');
        $r = $this->issued();

        $this->resend($admin, $r)->assertOk()->assertJson(['ok' => true]);

        $event = RequestEvent::where('action', 'email_resent')->sole();
        $this->assertSame($r->id, $event->request_id);
        $this->assertSame('staff', $event->actor_type);
        $this->assertSame($admin->id, $event->actor_id);
        Mail::assertNothingSent();
        $this->assertSame('issued', $r->fresh()->stage);
    }

    public function test_the_job_mails_the_voucher_again_once_per_resend(): void
    {
        $admin = $this->staff('admin');
        $r = $this->issued();

        $this->resend($admin, $r)->assertOk();
        $this->job();
        $this->job();

        Mail::assertSent(RequestMail::class, 1);
        Mail::assertSent(RequestMail::class, fn ($m) => $m->kind === 'voucher' && $m->hasTo('maria@example.com'));
        $this->assertSame(1, RequestEvent::where('action', 'emailed')->count());
        $this->assertNotNull(Voucher::where('request_id', $r->id)->value('emailed_at'));

        // sent, so a new resend is fine and is a new mail
        $this->resend($admin, $r)->assertOk();
        $this->job();
        Mail::assertSent(RequestMail::class, 2);
    }

    public function test_a_second_click_while_one_is_waiting_is_refused(): void
    {
        $admin = $this->staff('admin');
        $r = $this->issued();

        $this->resend($admin, $r)->assertOk();
        $this->resend($admin, $r, 3)->assertStatus(409)->assertJsonPath('message', 'An email is already on its way.');

        $this->assertSame(1, RequestEvent::where('action', 'email_resent')->count());
    }

    public function test_a_resend_that_kept_failing_does_not_block_a_new_one_for_ever(): void
    {
        $admin = $this->staff('admin');
        $r = $this->issued();
        $this->resend($admin, $r)->assertOk();
        $eventId = RequestEvent::where('action', 'email_resent')->value('id');
        DB::table('request_emails')->insert(['event_id' => $eventId, 'attempts' => SendRequestEmails::MAX_ATTEMPTS, 'error' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        $this->resend($admin, $r)->assertOk();

        $this->assertSame(2, RequestEvent::where('action', 'email_resent')->count());
    }

    public function test_imported_requests_can_be_resent_though_the_job_never_mails_them_on_its_own(): void
    {
        $admin = $this->staff('admin');
        $r = $this->issued(source: 'import');
        RequestEvent::record($r->id, 'code_created', 'system', null, 'approved', 'issued');

        $this->job();
        Mail::assertNothingSent();

        $this->resend($admin, $r)->assertOk();
        $this->job();
        Mail::assertSent(RequestMail::class, 1);
    }

    public function test_only_an_issued_request_with_an_active_voucher_can_be_resent(): void
    {
        $admin = $this->staff('admin');

        $used = $this->issued(voucher: 'used', dr: 'MADBDR0000000002');
        $this->resend($admin, $used, 3)->assertStatus(409)->assertJsonPath('message', 'The customer already used this voucher, so it is not sent again.');

        $failed = $this->issued(voucher: 'failed', dr: 'MADBDR0000000003');
        $this->resend($admin, $failed, 3)->assertStatus(409);

        $noVoucher = VoucherRequest::create([
            'ticket_no' => 'RTV-1-4', 'customer_id' => $this->customer->id, 'dr_no' => 'MADBDR0000000004', 'customer_dr' => 'MADBDR0000000004',
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-18', 'pcs_claimed' => 1, 'source' => 'customer', 'stage' => 'approved',
            'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'),
        ]);
        $this->resend($admin, $noVoucher, 3)->assertStatus(409);

        $this->resend($admin, new VoucherRequest(['id' => 99999]), 3)->assertNotFound();
        $this->assertSame(0, RequestEvent::where('action', 'email_resent')->count());
    }

    public function test_a_voucher_used_after_the_click_is_not_mailed(): void
    {
        $admin = $this->staff('admin');
        $r = $this->issued();
        $this->resend($admin, $r)->assertOk();

        Voucher::where('request_id', $r->id)->update(['status' => 'used']);
        $this->job();

        Mail::assertNothingSent();
    }

    public function test_who_may_resend(): void
    {
        $as = $this->staff('account_specialist');
        $other = $this->staff('account_specialist');
        $mine = $this->issued($as, dr: 'MADBDR0000000011');
        $theirs = $this->issued($other, dr: 'MADBDR0000000012');

        $this->resend($as, $mine)->assertOk();
        $this->resend($as, $theirs, 3)->assertNotFound(); // not theirs to see
        $this->resend($this->staff('logistics'), $mine, 1)->assertForbidden(); // no vouchers.resend
        $this->resend($this->staff('admin'), $theirs)->assertOk(); // Admin sees every request

        $this->assertSame(2, RequestEvent::where('action', 'email_resent')->count());
    }

    public function test_the_request_screen_offers_resend_only_while_the_code_is_live(): void
    {
        $admin = $this->staff('admin');
        $live = $this->issued();
        $used = $this->issued(voucher: 'used', dr: 'MADBDR0000000002');
        $c = $this->acting($admin);

        $r = $this->assertMaxQueries(3, fn () => $c->getJson("/api/requests/{$live->id}")->assertOk());
        $this->assertContains('resend', $r->json('request.actions'));
        $this->assertNotContains('resend', $this->acting($admin)->getJson("/api/requests/{$used->id}")->json('request.actions'));
        $this->assertNotContains('resend', $this->acting($this->staff('logistics'))->getJson("/api/requests/{$live->id}")->json('request.actions'));
    }

    public function test_the_permission_follows_view_and_defaults_to_admin_and_the_account_specialist(): void
    {
        $this->assertTrue($this->staff('admin')->hasPermission('vouchers.resend'));
        $this->assertTrue($this->staff('account_specialist')->hasPermission('vouchers.resend'));
        $this->assertFalse($this->staff('logistics')->hasPermission('vouchers.resend'));

        // the migration gives it to the same two roles on an install that already has them
        DB::table('role_permissions')->whereIn('permission_id', DB::table('permissions')->where('code', 'vouchers.resend')->pluck('id'))->delete();
        DB::table('permissions')->where('code', 'vouchers.resend')->delete();
        Role::forgetCache();
        (require database_path('migrations/2026_12_22_000005_add_vouchers_resend_permission.php'))->up();
        (require database_path('migrations/2026_12_22_000005_add_vouchers_resend_permission.php'))->up();

        $holders = Role::whereHas('permissions', fn ($q) => $q->where('code', 'vouchers.resend'))->orderBy('code')->pluck('code')->all();
        $this->assertSame(['account_specialist', 'admin'], $holders);
    }
}
