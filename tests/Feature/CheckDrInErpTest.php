<?php

namespace Tests\Feature;

use App\Jobs\CheckDrInErp;
use App\Models\Customer;
use App\Models\CustomerBosCode;
use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\RequestLine;
use App\Models\Setting;
use App\Models\SyncRun;
use App\Models\User;
use App\Models\VoucherRequest;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CheckDrInErpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([IssueTypeSeeder::class, SettingSeeder::class]);

        Schema::connection('erp')->create('net_delivered', function (Blueprint $t) {
            $t->id();
            $t->string('dr_no', 50);
            $t->string('dr_cust_no', 50)->nullable();
            $t->string('dr_item_code', 50);
            $t->decimal('dr_unit_price', 18, 6)->nullable();
            $t->decimal('dr_net_qty', 18, 6)->nullable();
            $t->decimal('dr_net_pcs', 18, 6)->nullable();
            $t->decimal('dr_ret_qty', 18, 6)->nullable();
            $t->decimal('dr_ret_pcs', 18, 6)->nullable();
            $t->decimal('dr_ret_amount', 18, 6)->nullable();
            $t->date('dr_received_date')->nullable();
        });
        Schema::connection('bvap')->create('vw_items_dbase', function (Blueprint $t) {
            $t->string('i_bositemcode', 30);
            $t->text('i_ebtitemdesc');
        });
        DB::connection('bvap')->table('vw_items_dbase')->insert([
            ['i_bositemcode' => '14000084', 'i_ebtitemdesc' => 'BROWN LARGE PCS'],
        ]);

        Carbon::setTestNow('2026-12-21 09:00:00'); // after the 08:00 recheck time, before 13:00
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function bos(string $dr, string $item, string $retPcs, string $retAmount, string $date = '2026-12-18'): void
    {
        DB::connection('erp')->table('net_delivered')->insert([
            'dr_no' => $dr, 'dr_cust_no' => 'CUST1', 'dr_item_code' => $item, 'dr_unit_price' => 1, 'dr_net_qty' => 100,
            'dr_net_pcs' => 100, 'dr_ret_qty' => $retPcs, 'dr_ret_pcs' => $retPcs, 'dr_ret_amount' => $retAmount, 'dr_received_date' => $date,
        ]);
    }

    private function claim(string $dr, int $pcs, array $over = []): VoucherRequest
    {
        $customer = Customer::firstOrCreate(['email' => 'maria@example.com'], ['name' => 'Maria Santos']);
        CustomerBosCode::firstOrCreate(['bos_cust_no' => 'CUST1'], ['customer_id' => $customer->id, 'confirmed_at' => now()]); // the code BOS() gives, confirmed

        return VoucherRequest::create([
            'ticket_no' => 'RTV-1-'.substr($dr, -4).$pcs, 'customer_id' => $customer->id, 'dr_no' => $dr, 'customer_dr' => $dr,
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-18', 'pcs_claimed' => $pcs, 'source' => 'customer', 'stage' => 'filed',
            'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'), ...$over,
        ]);
    }

    private function run_(): void
    {
        (new CheckDrInErp)->handle();
    }

    public function test_matching_pieces_auto_validate_and_copy_the_returned_lines_with_item_names(): void
    {
        $this->bos('VICBDR1', '14000084', '71', '615.333357');
        $this->bos('VICBDR1', '14000999', '0', '0'); // delivered, nothing returned: not a line
        $req = $this->claim('VICBDR1', 71);
        Carbon::setTestNow('2026-12-21 07:00:00'); // before the first recheck time: a plain first check

        $this->run_();

        $req->refresh();
        $this->assertSame(['ok', 71, '615.33', true], [$req->erp_status, $req->pcs_erp, $req->amount_computed, $req->auto_validated]);
        $this->assertSame(['approved', '615.33'], [$req->stage, $req->amount_approved]); // a match is approved by the system
        $this->assertNotNull($req->approved_at);
        $this->assertNull($req->approved_by);
        $this->assertSame(['2026-12-18', 'CUST1'], [$req->bos_received_date->toDateString(), $req->bos_cust_no]);
        $line = RequestLine::sole();
        $this->assertSame(['14000084', 'BROWN LARGE PCS', 71, '615.33'], [$line->item_code, $line->item_desc, $line->pcs, $line->amount]);

        $this->assertSame(['erp_checked', 'approved'], RequestEvent::orderBy('id')->pluck('action')->all());
        $approved = RequestEvent::where('action', 'approved')->sole();
        $this->assertSame(['system', 'filed', 'approved'], [$approved->actor_type, $approved->from_stage, $approved->to_stage]);
        $event = RequestEvent::where('action', 'erp_checked')->sole();
        $this->assertSame(['erp_checked', 'system'], [$event->action, $event->actor_type]);
        $this->assertSame(['CUST1'], $event->meta['bos_customer_codes']);
        $this->assertTrue($event->meta['date_matches']);
        $run = SyncRun::sole();
        $this->assertSame(['erp_check', 'done', 1, 1, 1], [$run->type, $run->status, $run->counts['checked'], $run->counts['ok'], $run->counts['approved']]);
        $log = DB::table('api_logs')->sole(); // slice 24a: one row for the one BOS read, no request number
        $this->assertSame(['erp', 'Check DR', 1, null, '{"rows":2}'], [$log->system, $log->call, $log->ok, $log->request_id, $log->response]);
        $this->assertStringContainsString('"dr_count":1', $log->request);
    }

    public function test_other_pieces_no_returns_and_a_missing_dr_all_wait_for_the_as(): void
    {
        $this->bos('MADBDR1', 'X', '8', '68');
        $this->bos('MADBDR2', 'X', '0', '0');
        $a = $this->claim('MADBDR1', 10);
        $b = $this->claim('MADBDR2', 10);
        $c = $this->claim('NOPE', 10);

        $this->run_();

        $this->assertSame(['no_match', 8, false], [$a->refresh()->erp_status, $a->pcs_erp, $a->auto_validated]);
        $this->assertSame(['no_match', 0], [$b->refresh()->erp_status, $b->pcs_erp]);
        $this->assertSame(['no_data', null], [$c->refresh()->erp_status, $c->pcs_erp]);
        $this->assertSame([null, null], [$c->bos_received_date, $c->bos_cust_no]);
        $this->assertStringContainsString('claim is 10 pcs', RequestEvent::where('request_id', $a->id)->value('note'));
    }

    public function test_the_price_limit_holds_a_tray_price_and_can_be_turned_off(): void
    {
        $this->bos('MADBDR1', 'X', '15', '3600'); // 240 a piece
        $held = $this->claim('MADBDR1', 15);

        $this->run_();
        $this->assertSame(['price_check', false], [$held->refresh()->erp_status, $held->auto_validated]);

        Setting::find('bos_price_check_on')->update(['value' => false]);
        $free = $this->claim('MADBDR1', 15, ['ticket_no' => 'RTV-1-2', 'customer_dr' => null]);

        $this->run_();
        $this->assertSame(['ok', true], [$free->refresh()->erp_status, $free->auto_validated]);
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->bos('VICBDR1', 'X', '5', '40');
        $this->claim('VICBDR1', 5);

        $this->run_();
        $this->run_();

        $this->assertSame(2, RequestEvent::count()); // the check and the approval, once
        $this->assertSame(1, RequestLine::count());
        $this->assertSame(1, SyncRun::count()); // the second run found nothing to do
    }

    public function test_a_waiting_claim_is_rechecked_only_after_a_recheck_time_and_validates_once_bos_has_it(): void
    {
        $req = $this->claim('LATE1', 5);
        Carbon::setTestNow('2026-12-21 07:00:00'); // before the first recheck time: a plain first check
        $this->run_();
        $this->assertSame('no_data', $req->refresh()->erp_status);

        $this->bos('LATE1', 'X', '5', '40'); // BOS gets the DR on its next sync
        Carbon::setTestNow('2026-12-21 09:00:00');

        $this->run_(); // 09:00: 08:00 has passed and no recheck has run yet, so this is the recheck
        $this->assertSame(['ok', true], [$req->refresh()->erp_status, $req->auto_validated]);
        $this->assertSame(['erp_check', 'erp_recheck'], SyncRun::orderBy('id')->pluck('type')->all());
        $this->assertSame([1], RequestLine::pluck('id')->all());
    }

    public function test_no_recheck_before_the_first_time_of_the_day_or_after_one_already_ran(): void
    {
        $req = $this->claim('LATE1', 5);
        Carbon::setTestNow('2026-12-21 07:00:00');
        $this->run_(); // first check (new claim)
        $this->bos('LATE1', 'X', '5', '40');

        $this->run_(); // 07:00: no configured time has passed
        $this->assertSame('no_data', $req->refresh()->erp_status);

        Carbon::setTestNow('2026-12-21 08:01:00');
        $this->run_();
        $this->assertSame('ok', $req->refresh()->erp_status);
        $this->assertSame(1, SyncRun::where('type', 'erp_recheck')->count());

        // a changed schedule: 13:00 passes, but a recheck already ran at 08:01, so only a run after 13:00 counts
        $other = $this->claim('LATE2', 5, ['ticket_no' => 'RTV-1-3', 'customer_dr' => null]);
        $this->run_(); // new claim: first check, not a recheck
        $this->assertSame('no_data', $other->refresh()->erp_status);
        $this->bos('LATE2', 'X', '5', '40');
        $this->run_();
        $this->assertSame('no_data', $other->refresh()->erp_status); // 08:01 run already counts for 08:00
        Carbon::setTestNow('2026-12-21 13:05:00');
        $this->run_();
        $this->assertSame('ok', $other->refresh()->erp_status);
    }

    public function test_old_and_non_filed_claims_are_not_rechecked(): void
    {
        $old = $this->claim('OLD1', 5);
        $old->forceFill(['erp_status' => 'no_data', 'created_at' => now()->subDays(8)])->save(); // past bos_recheck_days (7)
        $moved = $this->claim('MOVED1', 5, ['ticket_no' => 'RTV-1-2', 'customer_dr' => null]);
        $moved->forceFill(['erp_status' => 'no_match', 'stage' => 'endorsed'])->save();
        $this->bos('OLD1', 'X', '5', '40');
        $this->bos('MOVED1', 'X', '5', '40');

        $this->run_();

        $this->assertSame(['no_data', 'no_match'], [$old->refresh()->erp_status, $moved->refresh()->erp_status]);
        $this->assertSame(0, SyncRun::count());
    }

    /** Runs $act once, the moment the job reads BOS (its slowest step), as a person acting while the job runs. */
    private function duringBosRead(callable $act): void
    {
        $done = false;
        DB::connection('erp')->listen(function (QueryExecuted $q) use ($act, &$done) {
            if (! $done && str_contains($q->sql, 'net_delivered')) {
                $done = true;
                $act();
            }
        });
    }

    public function test_a_reject_made_while_bos_is_read_wins_and_the_job_writes_nothing(): void
    {
        $this->bos('VICBDR1', '14000084', '71', '615.33');
        $req = $this->claim('VICBDR1', 71);
        Carbon::setTestNow('2026-12-21 07:00:00');
        $this->duringBosRead(function () use ($req) {
            Carbon::setTestNow('2026-12-21 07:00:01');
            $req->fresh()->forceFill(['stage' => 'rejected', 'remarks' => 'Spam'])->save();
        });

        $this->run_();

        $req->refresh();
        $this->assertSame(['rejected', 'pending', null], [$req->stage, $req->erp_status, $req->amount_approved]);
        $this->assertSame(0, RequestEvent::count());
        $this->assertSame(0, RequestLine::count());
        $counts = SyncRun::sole()->counts;
        $this->assertSame([1, 1, 0], [$counts['checked'], $counts['changed'], $counts['approved']]);
    }

    public function test_a_claim_endorsed_while_bos_is_read_is_not_auto_approved_and_one_still_filed_is_checked_next_run(): void
    {
        $this->bos('VICBDR1', '14000084', '71', '615.33');
        $this->bos('VICBDR2', '14000084', '10', '86.67');
        $endorsed = $this->claim('VICBDR1', 71);
        $edited = $this->claim('VICBDR2', 10);
        Carbon::setTestNow('2026-12-21 07:00:00');
        $as = User::factory()->create();
        $this->duringBosRead(function () use ($endorsed, $edited, $as) {
            Carbon::setTestNow('2026-12-21 07:00:01');
            $endorsed->fresh()->forceFill(['stage' => 'endorsed', 'endorsed_by' => $as->id, 'endorsed_at' => now()])->save();
            $edited->fresh()->forceFill(['notes' => 'Box 2 too'])->save(); // still filed, but changed since the read
        });

        $this->run_();

        $this->assertSame(['endorsed', 'pending'], [$endorsed->fresh()->stage, $endorsed->fresh()->erp_status]);
        $this->assertSame(['filed', 'pending'], [$edited->fresh()->stage, $edited->fresh()->erp_status]);
        $this->assertSame(0, RequestEvent::count());

        Carbon::setTestNow('2026-12-21 07:01:00');
        $this->run_(); // the next minute: the edited claim is read again and approved; the endorsed one is left to Logistics

        $this->assertSame(['approved', 'ok'], [$edited->fresh()->stage, $edited->fresh()->erp_status]);
        $this->assertSame('endorsed', $endorsed->fresh()->stage);
        $this->assertSame([$edited->id], RequestEvent::where('action', 'approved')->pluck('request_id')->all());
    }

    public function test_one_claim_costs_a_handful_of_queries_and_bos_is_only_read(): void
    {
        $this->bos('VICBDR1', '14000084', '71', '615.33');
        $this->claim('VICBDR1', 71);
        DB::connection('erp')->enableQueryLog();

        // settings 1, last recheck 1, claims 1, sync_runs 2, BOS 1, items 1, lines 1, request 1, events 2, api_logs 1 = 12
        $this->assertMaxQueries(13, fn () => $this->run_());

        foreach (DB::connection('erp')->getQueryLog() as $q) {
            $this->assertStringStartsWith('select', strtolower($q['query']));
        }
    }

    public function test_a_match_over_the_cap_endorsed_or_with_a_price_check_is_not_auto_approved(): void
    {
        Setting::find('auto_approve_limit')->update(['value' => '500.00']);
        $this->bos('CAPBDR1', 'X', '71', '615.33');
        $this->bos('CAPBDR2', 'X', '5', '40');
        $this->bos('CAPBDR3', 'X', '5', '40');
        $over = $this->claim('CAPBDR1', 71); // 615.33 is over the 500.00 cap
        $under = $this->claim('CAPBDR2', 5, ['ticket_no' => 'RTV-1-2', 'customer_dr' => null]);
        $endorsed = $this->claim('CAPBDR3', 5, ['ticket_no' => 'RTV-1-3', 'customer_dr' => null]);
        VoucherRequest::whereKey($endorsed->id)->update(['endorsed_by' => User::factory()->create()->id]);

        $this->run_();

        $this->assertSame(['filed', 'ok', true], [$over->refresh()->stage, $over->erp_status, $over->auto_validated]); // still marked, but the AS looks
        $this->assertSame(['approved', '40.00'], [$under->refresh()->stage, $under->amount_approved]);
        $this->assertSame('filed', $endorsed->refresh()->stage); // someone already took it
        $this->assertSame(1, RequestEvent::where('action', 'approved')->count());
    }

    /** QA-13: the system never approves above the highest voucher amount, with no auto-approve cap or a higher one. */
    public function test_a_match_over_the_highest_voucher_amount_waits_for_a_person(): void
    {
        $this->bos('MAXBDR1', 'X', '500', '20000.01');
        $this->bos('MAXBDR2', 'X', '500', '20000');
        $over = $this->claim('MAXBDR1', 500);
        $at = $this->claim('MAXBDR2', 500, ['ticket_no' => 'RTV-1-2']);

        $this->run_();
        $this->assertSame(['filed', 'ok'], [$over->refresh()->stage, $over->erp_status]);
        $this->assertSame(['approved', '20000.00'], [$at->refresh()->stage, $at->amount_approved]);

        Setting::find('auto_approve_limit')->update(['value' => '50000.00']);
        $this->bos('MAXBDR3', 'X', '500', '20000.01');
        $again = $this->claim('MAXBDR3', 500, ['ticket_no' => 'RTV-1-3']);
        $this->run_();
        $this->assertSame(['filed', 'ok'], [$again->refresh()->stage, $again->erp_status]);
    }

    /** QA-24: the customer types the date, so BOS's own date decides. The age counts from the filing, however late BOS syncs. */
    public function test_a_delivery_that_was_over_180_days_old_by_bos_waits_for_a_person(): void
    {
        $this->bos('MADBDR1', 'X', '5', '40', '2026-06-23'); // 181 days before today
        $this->bos('MADBDR2', 'X', '5', '40', '2026-06-24');
        $old = $this->claim('MADBDR1', 5); // typed as Dec 18
        $edge = $this->claim('MADBDR2', 5);
        $late = $this->claim('MADBDR3', 5);
        $this->run_();

        $this->assertSame(['filed', 'ok', null, null], [$old->refresh()->stage, $old->erp_status, $old->approved_at, $old->amount_approved]);
        $this->assertStringEndsWith('Not approved: by BOS this delivery was over 180 days old when it was filed. Held for the AS.', RequestEvent::where('request_id', $old->id)->sole()->note);
        $this->assertSame('approved', $edge->refresh()->stage);

        Carbon::setTestNow('2026-12-23 14:00:00'); // BOS gets it two days later: still 180 days when it was filed
        $this->bos('MADBDR3', 'X', '5', '40', '2026-06-24');
        $this->run_();
        $this->assertSame(['approved', 'filed'], [$late->refresh()->stage, $old->refresh()->stage]);
        $this->assertSame(1, RequestEvent::where('request_id', $old->id)->count()); // held once, not every minute
    }

    public function test_only_a_confirmed_code_is_auto_approved_the_others_are_flagged(): void
    {
        foreach (['VICBDR1', 'VICBDR2', 'VICBDR3', 'VICBDR4'] as $dr) {
            $this->bos($dr, '14000084', '5', '50');
        }
        $b = $this->claim('VICBDR2', 5); // the helper makes CUST1 confirmed, so unconfirm it
        CustomerBosCode::where('bos_cust_no', 'CUST1')->update(['confirmed_at' => null]);
        $other = Customer::create(['email' => 'new@example.com', 'name' => 'New']);
        $c = $this->claim('VICBDR3', 5, ['customer_id' => $other->id]); // no codes at all
        CustomerBosCode::create(['customer_id' => $other->id, 'bos_cust_no' => 'ELSE', 'confirmed_at' => now()]);
        $d = $this->claim('VICBDR4', 5, ['customer_id' => $other->id]); // has a code, but not CUST1

        $this->assertMaxQueries(30, fn () => $this->run_());

        $this->assertSame(['filed', 'ok', 'unconfirmed'], [$b->refresh()->stage, $b->erp_status, $b->bos_code_status]);
        $this->assertSame(['filed', 'ok', 'mismatch'], [$c->refresh()->stage, $c->erp_status, $c->bos_code_status]);
        $this->assertSame('mismatch', $d->refresh()->bos_code_status);
        $this->assertSame('unconfirmed', RequestEvent::where('request_id', $b->id)->where('action', 'erp_checked')->sole()->meta['bos_code_status']);

        CustomerBosCode::where('bos_cust_no', 'CUST1')->update(['confirmed_at' => now()]);
        $e = $this->claim('VICBDR1', 5, ['ticket_no' => 'RTV-X', 'customer_dr' => null]);
        $this->run_();
        $this->assertSame(['approved', 'confirmed'], [$e->refresh()->stage, $e->bos_code_status]);
    }

    /** QA-07: BOS has the DR under the customer's own confirmed code, so the approved claim holds the delivery, unless another one does. */
    public function test_an_auto_approved_claim_holds_its_delivery_and_waits_when_another_request_holds_it(): void
    {
        $this->bos('MADBDR0000000001', '14000084', '5', '50');
        $this->bos('MADBDR0000000002', '14000084', '5', '50');
        $free = $this->claim('MADBDR0000000001', 5, ['customer_dr' => null, 'dr_key' => 'MAD000001']);
        $late = $this->claim('MADBDR0000000002', 5, ['customer_dr' => null, 'dr_key' => 'MAD000002']);
        $other = Customer::create(['email' => 'new@example.com', 'name' => 'New']);
        $holder = $this->claim('MADBDR0000000002', 9, ['customer_dr' => 'MAD000002', 'dr_key' => 'MAD000002', 'customer_id' => $other->id, 'stage' => 'endorsed']);

        $this->run_();

        $this->assertSame(['approved', 'MAD000001'], [$free->refresh()->stage, $free->customer_dr]);
        $this->assertSame(['filed', null, 'ok', null], [$late->refresh()->stage, $late->customer_dr, $late->erp_status, $late->amount_approved]);
        $this->assertStringEndsWith('Held for the AS.', RequestEvent::where('request_id', $late->id)->sole()->note);
        $this->assertSame('MAD000002', $holder->refresh()->customer_dr);
        $counts = SyncRun::latest('id')->first()->counts;
        $this->assertSame([2, 2, 1], [$counts['checked'], $counts['ok'], $counts['approved']]);
    }

    public function test_with_auto_approval_off_a_matching_claim_waits_for_a_person(): void
    {
        Setting::find('auto_approve_on')->update(['value' => false]);
        $this->bos('MADBDR0000000001', '14000084', '5', '50');
        $r = $this->claim('MADBDR0000000001', 5);

        $this->run_();

        $this->assertSame(['filed', 'ok', null], [$r->refresh()->stage, $r->erp_status, $r->amount_approved]);
        $this->assertStringEndsWith('auto-approval is off. Held for the AS.', RequestEvent::where('request_id', $r->id)->sole()->note);

        Setting::find('auto_approve_on')->update(['value' => true]);
        $this->run_(); // turning it on again approves nothing that was already waiting
        $this->assertSame('filed', $r->refresh()->stage);
    }

    public function test_a_held_claim_is_approved_once_its_code_is_confirmed(): void
    {
        foreach (['VICBDR1', 'VICBDR2', 'VICBDR3', 'VICBDR4'] as $dr) {
            $this->bos($dr, '14000084', '5', '50');
        }
        $held = $this->claim('VICBDR1', 5);
        $endorsed = $this->claim('VICBDR2', 5);
        $ra = $this->claim('VICBDR3', 5, ['source' => 'ra', 'customer_dr' => null]);
        $this->claim('VICBDR4', 5);
        CustomerBosCode::query()->update(['confirmed_at' => null]);
        $this->run_();
        $this->assertSame(['filed', 'unconfirmed'], [$held->refresh()->stage, $held->bos_code_status]);
        VoucherRequest::whereKey($endorsed->id)->update(['endorsed_by' => User::factory()->create()->id]);

        $this->run_(); // nothing changed: nothing is picked up again
        $this->assertSame(1, RequestEvent::where('request_id', $held->id)->where('action', 'erp_checked')->count());

        CustomerBosCode::query()->update(['confirmed_at' => now()]); // an admin confirms CUST1
        $this->run_();

        $this->assertSame(['approved', 'confirmed'], [$held->refresh()->stage, $held->bos_code_status]);
        $this->assertSame(['filed', 'unconfirmed'], [$endorsed->refresh()->stage, $endorsed->bos_code_status]); // someone endorsed it: left to Logistics
        $this->assertSame('filed', $ra->refresh()->stage); // RA is never auto-approved
        $this->assertSame(2, RequestEvent::where('request_id', $held->id)->where('action', 'erp_checked')->count());
    }

    public function test_a_customer_with_no_codes_is_unmapped(): void
    {
        $this->bos('VICBDR1', '14000084', '5', '50');
        $r = $this->claim('VICBDR1', 5);
        CustomerBosCode::query()->delete();

        $this->run_();

        $this->assertSame(['filed', 'unmapped'], [$r->refresh()->stage, $r->bos_code_status]);
    }

    public function test_a_price_check_claim_stays_filed(): void
    {
        $this->bos('MADBDR1', 'X', '15', '3600');
        $held = $this->claim('MADBDR1', 15);

        $this->run_();

        $this->assertSame(['price_check', 'filed', null], [$held->refresh()->erp_status, $held->stage, $held->amount_approved]);
    }

    public function test_an_idle_run_is_cheap(): void
    {
        $this->assertMaxQueries(3, fn () => $this->run_()); // settings, last recheck, claims
    }

    public function test_a_bos_failure_marks_the_run_failed_keeps_the_claim_pending_and_leaks_no_connection_details(): void
    {
        $req = $this->claim('VICBDR1', 5);
        Schema::connection('erp')->drop('net_delivered');

        $this->run_();

        $run = SyncRun::sole();
        $this->assertSame('failed', $run->status);
        $this->assertStringNotContainsString('Connection:', $run->error);
        $this->assertSame('pending', $req->refresh()->erp_status);
    }

    public function test_the_item_view_being_down_only_drops_the_names(): void
    {
        $this->bos('VICBDR1', '14000084', '5', '40');
        $req = $this->claim('VICBDR1', 5);
        Schema::connection('bvap')->drop('vw_items_dbase');

        $this->run_();

        $this->assertSame('ok', $req->refresh()->erp_status);
        $this->assertNull(RequestLine::sole()->item_desc);
    }

    public function test_the_migration_fills_the_bos_fields_of_claims_checked_before_they_existed(): void
    {
        $r = $this->claim('OLD1', 5);
        RequestEvent::record($r->id, 'erp_checked', 'system', meta: ['bos_customer_codes' => ['CUST9', 'CUST8'], 'bos_received_date' => '2026-12-17']);
        RequestEvent::record($r->id, 'erp_checked', 'system', meta: ['bos_customer_codes' => ['CUST1'], 'bos_received_date' => '2026-12-18']); // the latest wins
        $none = $this->claim('OLD2', 5, ['ticket_no' => 'RTV-1-2', 'customer_dr' => null]);

        $migration = require database_path('migrations/2026_12_21_000008_add_bos_fields_to_voucher_requests.php');
        $migration->down();
        $migration->up();

        $r = VoucherRequest::find($r->id);
        $this->assertSame(['2026-12-18', 'CUST1'], [$r->bos_received_date->toDateString(), $r->bos_cust_no]);
        $this->assertSame([null, null], [VoucherRequest::find($none->id)->bos_received_date, VoucherRequest::find($none->id)->bos_cust_no]);
    }

    public function test_it_is_on_the_schedule(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('check-dr-in-erp')->assertSuccessful();
    }
}
