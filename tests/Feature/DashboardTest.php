<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\RequestLine;
use App\Models\Role;
use App\Models\User;
use App\Models\VoucherRequest;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The three endpoints behind the admin Dashboard (GET /api/dashboard, /eggs, /vouchers). */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class]);
        IssueType::cached();
        $this->travelTo(now()->setTime(15, 0)); // a fixed hour, so "days ago" cannot slip over midnight mid-test
    }

    private function as(string $role): static
    {
        $user = User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
        Role::cached($user->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function make(string $stage = 'filed', int $daysAgo = 1, array $over = []): VoucherRequest
    {
        $this->n++;
        $c = Customer::firstOrCreate(['email' => "c{$this->n}@example.com"], ['name' => "Customer {$this->n}"]);
        $at = now()->subDays($daysAgo);

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-{$this->n}-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "DR{$this->n}", 'customer_dr' => "DR{$this->n}",
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-01', 'issue_type_id' => IssueType::where('code', 'wrong_sku_delivered')->value('id'),
            'pcs_claimed' => 10, 'source' => 'customer', 'stage' => $stage, 'created_at' => $at, 'updated_at' => $at, ...$over,
        ]));
    }

    private function call3(string $url, string $role = 'admin', int $queries = 3)
    {
        $user = $this->as($role);

        return $this->assertMaxQueries($queries, fn () => $user->getJson($url)->assertOk());
    }

    public function test_only_users_who_manage_see_the_dashboard_endpoints(): void
    {
        $urls = ['/api/dashboard', '/api/dashboard/eggs', '/api/dashboard/vouchers'];
        foreach ($urls as $url) {
            $this->getJson($url)->assertUnauthorized(); // before anyone signs in: the session sticks
        }
        foreach ($urls as $url) {
            $this->as('logistics')->getJson($url)->assertForbidden();
            $this->as('account_specialist')->getJson($url)->assertForbidden();
        }
    }

    public function test_the_claims_the_open_counts_and_why_customers_claimed(): void
    {
        $under = IssueType::where('code', 'un_served')->value('id');
        $this->make('filed', 1);                                         // this period, 10 pcs, breakages
        $this->make('endorsed', 5, ['issue_type_id' => $under, 'pcs_claimed' => 25]);
        $this->make('returned', 3);
        $this->make('issued', 40);                                        // the period before
        $this->make('rejected', 2);                                       // closed: not a claim, not open
        $this->make('filed', 100);                                        // older than both, but still open

        $res = $this->call3('/api/dashboard');

        $res->assertJsonPath('claims.n', 3)->assertJsonPath('claims.pcs', 45)->assertJsonPath('claims.prev_pcs', 10)
            ->assertJsonPath('open', ['review' => 2, 'logistics' => 1, 'returned' => 1])
            ->assertJsonPath('why.0', ['name' => 'Un-served', 'code' => 'un_served', 'pcs' => 25])
            ->assertJsonPath('why.1.pcs', 20);
    }

    public function test_the_period_is_7_30_or_90_days_and_anything_else_is_30(): void
    {
        $this->make('filed', 20);

        $this->call3('/api/dashboard?days=7')->assertJsonPath('days', 7)->assertJsonPath('claims.n', 0);
        $this->call3('/api/dashboard?days=90')->assertJsonPath('days', 90)->assertJsonPath('claims.n', 1);
        $this->call3('/api/dashboard?days=12')->assertJsonPath('days', 30)->assertJsonPath('claims.n', 1);
    }

    public function test_compare_is_true_only_when_the_records_reach_back_to_the_period_before(): void
    {
        $this->make('filed', 5);
        $this->call3('/api/dashboard')->assertJsonPath('compare', false);

        $this->make('filed', 59);
        $this->call3('/api/dashboard')->assertJsonPath('compare', true);
    }

    public function test_the_oldest_waiting_come_by_last_stage_change_and_need_you_counts_what_the_admin_can_act_on(): void
    {
        $old = $this->make('filed', 9);
        $moved = $this->make('endorsed', 20);
        RequestEvent::record($moved->id, 'endorsed', 'staff', null, 'filed', 'endorsed');
        DB::table('request_events')->where('request_id', $moved->id)->update(['created_at' => now()->subDays(2)]); // moved 2 days ago
        $newest = $this->make('filed', 1);

        $res = $this->call3('/api/dashboard');

        $this->assertSame([$old->id, $moved->id, $newest->id], array_column($res->json('waiting'), 'id'));
        $this->assertSame('To verify', $res->json('waiting.0.status'));
        $res->assertJsonPath('need.n', 3)->assertJsonPath('need.oldest', $old->id);
    }

    /** QA-14: which requests waited longest is found before their names are read. */
    public function test_the_waiting_list_takes_the_oldest_and_leaves_out_deleted_closed_and_imported_ones(): void
    {
        $this->make('filed', 30, ['deleted_at' => now()]);
        $this->make('rejected', 29);
        $this->make('filed', 28, ['source' => 'import']);
        $tie = [$this->make('returned', 27), $this->make('filed', 27)]; // the same moment: the older request first
        for ($i = 0; $i < 20; $i++) {
            $this->make('filed', 1);
        }
        $ra = $this->make('filed', 26, ['source' => 'ra']);

        $res = $this->call3('/api/dashboard');

        $this->assertSame([$tie[0]->id, $tie[1]->id, $ra->id], array_column($res->json('waiting'), 'id'));
        $this->assertSame(Customer::find($tie[0]->customer_id)->name, $res->json('waiting.0.customer'));
        $res->assertJsonPath('need.oldest', $tie[1]->id);
    }

    public function test_a_request_the_admin_endorsed_does_not_need_the_admin(): void
    {
        $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
        $this->make('endorsed', 3, ['endorsed_by' => $admin->id]);
        Role::cached($admin->role_id);
        app('auth')->forgetGuards();

        $res = $this->assertMaxQueries(3, fn () => $this->withSession(['login_web_'.sha1(SessionGuard::class) => $admin->id])->getJson('/api/dashboard')->assertOk());

        $res->assertJsonPath('need.n', 0)->assertJsonPath('need.oldest', null)->assertJsonPath('open.logistics', 1);
    }

    /** QA-09, user's decision 2026-12-24: old imported requests hide the real ones, so they are not open work; the totals keep them. */
    public function test_imported_requests_are_in_the_totals_but_not_in_what_is_open(): void
    {
        $this->make('filed', 400, ['source' => 'import', 'customer_dr' => null]);
        foreach (['filed', 'returned', 'endorsed', 'approved'] as $stage) {
            $this->make($stage, 3, ['source' => 'import', 'customer_dr' => null]);
        }
        $real = $this->make('filed', 2);

        $r = $this->call3('/api/dashboard');

        $this->assertSame(['review' => 1, 'logistics' => 0, 'returned' => 0], $r->json('open'));
        $this->assertSame([1, $real->id], [$r->json('need.n'), $r->json('need.oldest')]);
        $this->assertSame([$real->id], array_column($r->json('waiting'), 'id'));
        $this->assertSame([5, 50], [$r->json('claims.n'), $r->json('claims.pcs')]);
    }

    public function test_approved_requests_without_a_voucher_and_mails_that_keep_failing_are_told(): void
    {
        $this->call3('/api/dashboard')->assertJsonPath('stuck', ['vouchers' => 0, 'mails' => 0]);

        $this->make('approved', 40, ['approved_at' => now()->subMinutes(31)]);
        $this->make('approved', 3, ['approved_at' => now()->subHours(5)]);
        $this->make('approved', 3, ['approved_at' => now()->subMinutes(5)]); // it may still come
        $this->make('approved', 3, ['approved_at' => now()->subHours(5), 'source' => 'import', 'customer_dr' => null]);
        $r = $this->make('issued', 3, ['approved_at' => now()->subHours(5)]);
        // [attempts, sent, days ago]: the first two are stuck
        foreach ([[5, false, 0], [40, false, 6], [4, false, 0], [6, true, 0], [40, false, 8]] as [$attempts, $sent, $ago]) {
            $e = RequestEvent::record($r->id, 'code_created', 'system');
            DB::table('request_emails')->insert(['event_id' => $e->id, 'attempts' => $attempts, 'sent_at' => $sent ? now() : null,
                'created_at' => now()->subDays($ago), 'updated_at' => now()]);
        }

        $this->call3('/api/dashboard')->assertJsonPath('stuck', ['vouchers' => 2, 'mails' => 2]);
    }

    public function test_which_eggs_uses_the_bos_lines_and_the_claim_when_bos_has_no_record(): void
    {
        $a = $this->make('filed', 2);
        RequestLine::create(['request_id' => $a->id, 'item_code' => '1', 'item_desc' => 'LARGE BROWN EGGS', 'pcs' => 30, 'price_per_pc' => '8', 'amount' => '240']);
        RequestLine::create(['request_id' => $a->id, 'item_code' => '2', 'item_desc' => 'MEDIUM WHITE EGGS', 'pcs' => 0, 'price_per_pc' => '8', 'amount' => '0']);
        $b = $this->make('filed', 3);
        RequestLine::create(['request_id' => $b->id, 'item_code' => '1', 'item_desc' => 'LARGE BROWN EGGS', 'pcs' => 12, 'price_per_pc' => '8', 'amount' => '96']);
        RequestLine::create(['request_id' => $b->id, 'item_code' => '9', 'item_desc' => null, 'pcs' => 4, 'price_per_pc' => '8', 'amount' => '32']);
        $this->make('filed', 4, ['pcs_claimed' => 7]); // no lines
        $this->make('rejected', 4, ['pcs_claimed' => 99]); // closed: left out
        $this->make('filed', 50, ['pcs_claimed' => 99]); // outside the period

        $items = $this->call3('/api/dashboard/eggs', 'admin', 2)->json('items');

        $this->assertSame(
            [['name' => 'LARGE BROWN EGGS', 'pcs' => 42], ['name' => 'DR not on record', 'pcs' => 7], ['name' => '9', 'pcs' => 4]],
            $items,
        );
    }

    public function test_voucher_cards_and_the_running_totals_start_at_zero_with_no_approvals(): void
    {
        $this->make('filed', 2);

        $res = $this->call3('/api/dashboard/vouchers', 'admin', 3);

        $res->assertJsonPath('approved', ['n' => 0, 'amt' => '0.00', 'diff' => '0.00'])->assertJsonPath('avg_secs', null)->assertJsonCount(31, 'series');
        $this->assertSame(['0.00'], array_values(array_unique(array_column($res->json('series'), 'a'))));
    }

    public function test_approvals_add_up_per_day_against_the_period_before_with_money_as_text(): void
    {
        $day = fn (int $n) => now()->subDays($n);
        $this->make('issued', 50, ['amount_approved' => '100.10', 'approved_at' => $day(45)]);                       // the period before
        $this->make('issued', 90, ['amount_approved' => '5.00', 'approved_at' => $day(80)]);                          // older than that
        $this->make('issued', 10, ['amount_approved' => '0.10', 'approved_at' => $day(5)->setTime(9, 0)]);
        $this->make('issued', 10, ['amount_approved' => '0.20', 'approved_at' => $day(5)->setTime(10, 0)]);
        $this->make('issued', 3, ['amount_approved' => '99.50', 'approved_at' => $day(0)->setTime(8, 0)]);          // today
        $res = $this->call3('/api/dashboard/vouchers', 'admin', 3);

        $res->assertJsonPath('approved.n', 3)->assertJsonPath('approved.amt', '99.80')->assertJsonPath('approved.diff', '-0.30');
        $series = $res->json('series');
        $this->assertCount(31, $series);
        $this->assertSame('105.10', $series[0]['a']);                       // the totals before the period: 5.00 + 100.10
        $this->assertSame('105.40', $series[25]['a']);                      // after day 5 ago (0.10 + 0.20): point 25 ends that day
        $this->assertSame('204.90', $series[30]['a']);                      // through tonight
        $this->assertSame(now()->toDateString(), $series[30]['d']);
        $this->assertSame(now()->subDays(30)->toDateString(), $series[0]['d']);
        $this->assertSame('0.00', $series[30]['b']);
    }

    public function test_used_codes_add_up_per_day_like_approvals(): void
    {
        $day = fn (int $n) => now()->subDays($n);
        $code = function (string $status, ?object $when, string $amount) {
            $r = $this->make('used', 10);
            DB::table('vouchers')->insert([
                'request_id' => $r->id, 'customer_id' => $r->customer_id, 'dr_no' => $r->dr_no, 'code' => 'C'.$r->id, 'amount' => $amount,
                'status' => $status, 'used_at' => $when, 'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        $code('used', $day(45), '100.10'); // the period before
        $code('used', $day(5)->setTime(9, 0), '0.10');
        $code('used', $day(0)->setTime(8, 0), '99.50');
        $code('active', null, '700.00'); // not used: never counted

        $res = $this->call3('/api/dashboard/vouchers', 'admin', 3);

        $res->assertJsonPath('used', ['n' => 2, 'amt' => '99.60', 'diff' => '-0.50']);
        $series = $res->json('series');
        $this->assertSame('100.10', $series[0]['b']);
        $this->assertSame('100.20', $series[25]['b']);
        $this->assertSame('199.70', $series[30]['b']);
    }

    public function test_the_time_to_approve_is_the_average_from_filed_to_approved(): void
    {
        $a = $this->make('issued', 3, ['amount_approved' => '10.00']);
        $b = $this->make('issued', 2, ['amount_approved' => '10.00']);
        DB::table('voucher_requests')->where('id', $a->id)->update(['approved_at' => $a->created_at->copy()->addHour()]);
        DB::table('voucher_requests')->where('id', $b->id)->update(['approved_at' => $b->created_at->copy()->addHours(3)]);

        $this->call3('/api/dashboard/vouchers', 'admin', 3)->assertJsonPath('avg_secs', 7200)->assertJsonPath('prev_avg_secs', null);
    }

    public function test_the_home_shell_costs_one_query_and_holds_no_data(): void
    {
        // who sees the Dashboard is decided in the browser from /api/me (isDash), so the shell is the same for everyone
        $admin = $this->as('admin');
        $this->assertMaxQueries(1, fn () => $admin->get('/home')->assertOk()->assertSee('x-data="dash"', false)->assertSee('staff screens arrive'));
    }
}
