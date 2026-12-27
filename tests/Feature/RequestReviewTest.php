<?php

namespace Tests\Feature;

use App\Http\Controllers\RequestReviewController;
use App\Models\Customer;
use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\ReturnReason;
use App\Models\Role;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherRequest;
use App\Support\SettingRules;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\ReturnReasonSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** POST /api/requests/{id}/review: endorse, return, approve and send back; the actions list on the detail JSON. */
class RequestReviewTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class, ReturnReasonSeeder::class]);
        IssueType::cached();
        SettingRules::all(); // warm, like a real request: approving reads the highest voucher amount
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
        Role::cached($user->role_id);

        return $user;
    }

    /** Sign in as $user for the next request. */
    private function acting(User $user): static
    {
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function make(string $stage = 'filed', ?User $specialist = null, array $over = []): VoucherRequest
    {
        $this->n++;
        $c = Customer::firstOrCreate(['email' => "c{$this->n}@example.com"], ['name' => "Customer {$this->n}"]);

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-{$this->n}-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "DR{$this->n}", 'customer_dr' => "DR{$this->n}",
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-01', 'issue_type_id' => IssueType::where('code', 'wrong_sku_delivered')->value('id'),
            'pcs_claimed' => 10, 'source' => 'customer', 'stage' => $stage, 'account_specialist_id' => $specialist?->id, ...$over,
        ]));
    }

    private function review(User $user, VoucherRequest $r, array $body, int $queries = 3)
    {
        $acting = $this->acting($user);

        return $this->assertMaxQueries($queries, fn () => $acting->postJson("/api/requests/{$r->id}/review", $body));
    }

    public function test_the_account_specialist_endorses_their_own_request(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->make('filed', $as, ['remarks' => 'old remark']);

        $this->review($as, $r, ['action' => 'endorse'])->assertOk()->assertJsonPath('request.stage', 'endorsed')->assertJsonPath('request.status', 'Logistics');

        $r->refresh();
        $this->assertSame(['endorsed', $as->id, null], [$r->stage, $r->endorsed_by, $r->remarks]);
        $this->assertNotNull($r->endorsed_at);
        $e = RequestEvent::sole();
        $this->assertSame(['endorsed', 'staff', $as->id, 'filed', 'endorsed'], [$e->action, $e->actor_type, $e->actor_id, $e->from_stage, $e->to_stage]);
    }

    /** QA-07: two customers claim one delivery and neither is proven; the first one endorsed holds it, and a reject lets it go again. */
    public function test_the_first_claim_endorsed_holds_the_delivery_and_a_reject_frees_it(): void
    {
        $as = $this->staff('account_specialist');
        $admin = $this->staff('admin');
        $a = $this->make('filed', $as, ['dr_no' => 'MADBDR0000037690', 'customer_dr' => null, 'dr_key' => 'MAD037690']);
        $b = $this->make('filed', $as, ['dr_no' => 'MADBDR0000037690', 'customer_dr' => null, 'dr_key' => 'MAD037690']);

        $this->review($as, $a, ['action' => 'endorse'])->assertOk();
        $this->assertSame('MAD037690', $a->refresh()->customer_dr);

        $this->review($as, $b, ['action' => 'endorse'])->assertStatus(409)
            ->assertJsonPath('message', "Another request already claims this delivery: {$a->ticket_no}. Return this one, or ask an admin to reject the other.");
        $this->assertSame(['filed', null, null], [$b->refresh()->stage, $b->endorsed_by, $b->customer_dr]);

        $this->review($admin, $a, ['action' => 'reject', 'from' => 'endorsed', 'remarks' => 'Not their delivery.'])->assertOk();
        $this->assertSame([null, 'MAD037690'], [$a->refresh()->customer_dr, $a->dr_key]);
        $this->review($as, $b, ['action' => 'endorse'])->assertOk();
        $this->assertSame('MAD037690', $b->refresh()->customer_dr);

        $this->review($admin, $a, ['action' => 'reopen'])->assertOk(); // back in line, but the delivery is taken
        $this->review($as, $a, ['action' => 'endorse'])->assertStatus(409);
    }

    /** QA-09: the old sheet moves an imported request, so no action does here, from any stage, and none is offered. */
    public function test_an_imported_request_is_view_only(): void
    {
        $admin = $this->staff('admin');
        $extra = ['reason' => 'attachment', 'remarks' => 'No.', 'amount' => '5.00'];
        foreach (RequestReviewController::ACTIONS as $action => [, $froms]) {
            foreach ($froms as $from) {
                $r = $this->make($from, null, ['source' => 'import', 'customer_dr' => null]);

                $this->review($admin, $r, ['action' => $action, 'from' => $from, ...$extra])->assertStatus(409)
                    ->assertJsonPath('message', 'This request came from the old sheet, so it is view only here.');
                $this->assertSame($from, $r->refresh()->stage, "{$action} from {$from}");
                $this->acting($admin)->getJson("/api/requests/{$r->id}")->assertOk()->assertJsonPath('request.actions', []);
            }
        }
        $this->assertSame(0, RequestEvent::count());
    }

    public function test_the_migration_keeps_todays_claims_and_frees_the_rejected_ones_and_goes_back(): void
    {
        $m = require database_path('migrations/2026_12_24_000003_hold_a_delivery_only_when_it_is_theirs.php');
        $filed = $this->make('filed');
        $rejected = $this->make('rejected');
        $old = $this->make('issued', null, ['source' => 'import', 'customer_dr' => null]);
        $m->down();
        $this->assertFalse(Schema::hasColumn('voucher_requests', 'dr_key'));

        $m->up();

        $this->assertSame([$filed->customer_dr, $filed->customer_dr], [$filed->refresh()->customer_dr, $filed->dr_key]);
        $this->assertSame([null, $rejected->customer_dr], [$rejected->refresh()->customer_dr, $rejected->dr_key]);
        $this->assertSame([null, null], [$old->refresh()->customer_dr, $old->dr_key]);

        $m->down(); // nobody else took it: the rejected claim has it back
        $this->assertSame($rejected->dr_key, DB::table('voucher_requests')->where('id', $rejected->id)->value('customer_dr'));
        $m->up();
    }

    public function test_returning_needs_remarks_and_keeps_them_for_the_customer(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->make('filed', $as);

        $this->review($as, $r, ['action' => 'return', 'remarks' => 'x'], 1)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertSame('filed', $r->refresh()->stage);

        $this->review($as, $r, ['action' => 'return', 'reason' => 'attachment', 'remarks' => ' The DR number can\'t be read. '])->assertOk()->assertJsonPath('request.stage', 'returned');

        $r->refresh();
        $this->assertSame(['returned', "Incorrect Attachments: The DR number can't be read."], [$r->stage, $r->remarks]);
        $e = RequestEvent::sole();
        $this->assertSame(['returned', 'filed', 'returned', "Incorrect Attachments: The DR number can't be read."], [$e->action, $e->from_stage, $e->to_stage, $e->note]);
    }

    public function test_logistics_approves_with_an_amount_and_it_is_saved_as_a_decimal(): void
    {
        $as = $this->staff('account_specialist');
        $lg = $this->staff('logistics');
        $r = $this->make('endorsed', $as, ['endorsed_by' => $as->id, 'amount_computed' => '615.33']);

        $this->review($lg, $r, ['action' => 'approve', 'amount' => '615.3'])->assertOk()->assertJsonPath('request.stage', 'approved')->assertJsonPath('request.amount_approved', '615.30');

        $r->refresh();
        $this->assertSame(['approved', $lg->id, '615.30'], [$r->stage, $r->approved_by, $r->amount_approved]);
        $this->assertNotNull($r->approved_at);
        $e = RequestEvent::sole();
        $this->assertSame(['approved', 'endorsed', 'approved', '615.30'], [$e->action, $e->from_stage, $e->to_stage, $e->meta['amount']]);
    }

    /** A request on $dr that already holds its voucher (issued). */
    private function holder(string $dr, string $code, array $over = []): VoucherRequest
    {
        $r = $this->make('issued', null, ['dr_no' => $dr, 'customer_dr' => null, 'source' => 'ra', ...$over]);
        Voucher::create(['request_id' => $r->id, 'customer_id' => $r->customer_id, 'dr_no' => $dr, 'code' => $code, 'amount' => '52.80', 'status' => 'active']);

        return $r;
    }

    public function test_approving_a_delivery_that_already_has_another_requests_voucher_is_a_409_naming_its_ticket(): void
    {
        $as = $this->staff('account_specialist');
        $lg = $this->staff('logistics');
        $byDr = $this->holder('MADBDR0000004902', 'MAD004902');
        $byCode = $this->holder('MADBDR0000037690', 'MAD037690');
        $same = $this->make('endorsed', $as, ['dr_no' => 'MADBDR0000004902', 'customer_dr' => 'MAD004902', 'endorsed_by' => $as->id]);
        $spelt = $this->make('endorsed', $as, ['dr_no' => 'MADBDR37690', 'customer_dr' => 'MAD037690', 'endorsed_by' => $as->id]); // the code only

        foreach ([[$same, $byDr], [$spelt, $byCode]] as [$r, $holder]) {
            $this->review($lg, $r, ['action' => 'approve', 'amount' => '79.20'])->assertStatus(409)
                ->assertJsonPath('message', "This delivery already has a voucher, on {$holder->ticket_no}.");
            $this->assertSame(['endorsed', null], [$r->refresh()->stage, $r->amount_approved]);
        }
        $this->assertSame(0, RequestEvent::count());
    }

    public function test_an_ra_request_whose_claim_already_has_its_voucher_cannot_be_approved(): void
    {
        $as = $this->staff('account_specialist');
        $claim = $this->holder('MADBDR0000037690', 'MAD037690', ['source' => 'customer', 'customer_dr' => 'MAD037690']);
        $ra = $this->make('filed', $as, ['dr_no' => 'MADBDR0000037690', 'customer_dr' => null, 'source' => 'ra']);

        $this->review($as, $ra, ['action' => 'approve', 'from' => 'filed', 'amount' => '52.80'])->assertStatus(409)
            ->assertJsonPath('message', "This delivery already has a voucher, on {$claim->ticket_no}.");
        $this->assertSame('filed', $ra->refresh()->stage);
    }

    public function test_an_ra_request_is_approved_by_its_specialist_or_an_admin_never_by_logistics(): void
    {
        $as = $this->staff('account_specialist');
        $lg = $this->staff('logistics');
        $body = ['action' => 'approve', 'from' => 'filed', 'amount' => '5'];
        $may = fn (User $u, VoucherRequest $r) => in_array('approve', $this->acting($u)->getJson("/api/requests/{$r->id}")->assertOk()->json('request.actions'), true);

        foreach ([$as, $this->staff('admin')] as $user) {
            $ra = $this->make('filed', $as, ['source' => 'ra', 'customer_dr' => null]);
            foreach ([$body, [...$body, 'amount' => '9000'], [...$body, 'confirmed' => true]] as $try) { // never asked to confirm first
                $this->review($lg, $ra, $try)->assertForbidden()->assertJsonPath('message', 'An RA request is approved by its account specialist or an admin.');
            }
            $this->assertSame(['filed', false, true], [$ra->refresh()->stage, $may($lg, $ra), $may($user, $ra)]);
            $this->review($user, $ra, $body)->assertOk();
        }
        $this->review($this->staff('account_specialist'), $this->make('filed', $as, ['source' => 'ra', 'customer_dr' => null]), $body)->assertNotFound(); // another one's
    }

    public function test_an_ra_request_is_never_returned_to_the_customer(): void
    {
        $as = $this->staff('account_specialist');
        $ra = $this->make('filed', $as, ['source' => 'ra', 'customer_dr' => null]);

        foreach ([$as, $this->staff('admin')] as $user) {
            $this->review($user, $ra, ['action' => 'return', 'reason' => 'attachment', 'remarks' => 'Wrong pieces.'])->assertStatus(422)
                ->assertJsonPath('message', 'An RA request is not returned to the customer. Approve it, or ask an admin to reject it.');
        }
        $this->assertSame(['filed', null, 0], [$ra->refresh()->stage, $ra->remarks, RequestEvent::count()]);

        $this->assertSame(['approve', 'ask_photo'], $this->acting($as)->getJson("/api/requests/{$ra->id}")->assertOk()->json('request.actions'));
        $ra->forceFill(['stage' => 'returned'])->save(); // one returned before the rule: no Fix either
        $this->assertSame([], $this->acting($as)->getJson("/api/requests/{$ra->id}")->assertOk()->json('request.actions'));
    }

    public function test_the_migration_puts_returned_ra_requests_back_to_filed_and_leaves_claims_alone(): void
    {
        $ra = $this->make('returned', null, ['source' => 'ra', 'customer_dr' => null, 'remarks' => 'Wrong pieces.']);
        $approved = $this->make('approved', null, ['source' => 'ra', 'customer_dr' => null]);
        $claim = $this->make('returned', null, ['remarks' => 'Add a photo.']);

        (require database_path('migrations/2026_12_24_000002_put_returned_ra_requests_back_to_filed.php'))->up();

        $this->assertSame(['filed', null], [$ra->refresh()->stage, $ra->remarks]);
        $this->assertSame(['approved', 'returned', 'Add a photo.'], [$approved->refresh()->stage, $claim->refresh()->stage, $claim->remarks]);
        $e = RequestEvent::sole();
        $this->assertSame([$ra->id, 'reopened', 'system', 'returned', 'filed'], [$e->request_id, $e->action, $e->actor_type, $e->from_stage, $e->to_stage]);
    }

    public function test_the_amount_must_be_pesos_above_zero(): void
    {
        $lg = $this->staff('logistics');
        $r = $this->make('endorsed');

        foreach ([null, '', '0', '0.00', '-5', 'abc', '10.999', '99999999999'] as $bad) {
            $this->review($lg, $r, ['action' => 'approve', 'amount' => $bad], 1)->assertUnprocessable()->assertJsonValidationErrors('amount');
        }
        $this->assertSame('endorsed', $r->refresh()->stage);
    }

    /** QA-13: nobody approves above the highest voucher amount, also when they say yes to the question. */
    public function test_an_amount_over_the_highest_voucher_is_refused_even_when_confirmed(): void
    {
        $lg = $this->staff('logistics');
        $r = $this->make('endorsed', null, ['amount_computed' => '15000.00']);

        foreach (['20000.01', '287208'] as $amount) {
            foreach ([false, true] as $confirmed) {
                $this->review($lg, $r, ['action' => 'approve', 'amount' => $amount, 'confirmed' => $confirmed])->assertUnprocessable()
                    ->assertJsonPath('message', 'The most a voucher can be is ₱20,000.00. Ask an admin.')->assertJsonMissingPath('confirm');
            }
        }
        $this->assertSame(['endorsed', 0], [$r->refresh()->stage, RequestEvent::count()]);

        $this->review($lg, $r, ['action' => 'approve', 'amount' => '20000'])->assertOk();
        $this->assertSame('20000.00', $r->refresh()->amount_approved);
    }

    /** QA-13: more than double what BOS says is asked about first; the same call with `confirmed` goes through, and the history says so. */
    public function test_an_amount_over_double_what_bos_says_is_asked_about_then_goes_through_once_confirmed(): void
    {
        $lg = $this->staff('logistics');
        $r = $this->make('endorsed', null, ['amount_computed' => '600.00', 'ticket_no' => 'RTV-A']);

        foreach (['1200.01' => '₱1,200.01', '6000' => '₱6,000.00'] as $amount => $shown) {
            $this->review($lg, $r, ['action' => 'approve', 'amount' => (string) $amount])->assertUnprocessable()->assertJsonPath('confirm', true)
                ->assertJsonPath('message', "BOS says ₱600.00 and you typed {$shown}. Approve it anyway?");
        }
        $this->assertSame(['endorsed', null, 0], [$r->refresh()->stage, $r->amount_approved, RequestEvent::count()]);

        $this->review($lg, $r, ['action' => 'approve', 'amount' => '6000', 'confirmed' => true])->assertOk();
        $this->assertSame(['approved', '6000.00'], [$r->refresh()->stage, $r->amount_approved]);
        $e = RequestEvent::sole();
        $this->assertSame(['approved', 'Asked about this amount, and confirmed it.', '6000.00'], [$e->action, $e->note, $e->meta['amount']]);

        $double = $this->make('endorsed', null, ['amount_computed' => '600.00', 'ticket_no' => 'RTV-B']);
        $this->review($lg, $double, ['action' => 'approve', 'amount' => '1200'])->assertOk(); // exactly double: not asked
        $this->assertNull(RequestEvent::where('request_id', $double->id)->sole()->note);
    }

    /** QA-13: with no BOS amount, the pieces at the highest price per piece (₱50.00) is what is usual. An RA request is asked about too. */
    public function test_with_no_bos_amount_the_pieces_decide_what_is_asked_about(): void
    {
        $as = $this->staff('account_specialist');
        $lg = $this->staff('logistics');

        $r = $this->make('endorsed'); // 10 pcs; amount_computed is 0.00 until BOS has one
        $this->review($lg, $r, ['action' => 'approve', 'amount' => '500.01'])->assertUnprocessable()->assertJsonPath('confirm', true)
            ->assertJsonPath('message', 'BOS has no amount for this delivery, and ₱500.01 is a lot for 10 pcs. Approve it anyway?');
        $this->review($lg, $r, ['action' => 'approve', 'amount' => '500'])->assertOk();

        $ra = $this->make('filed', $as, ['source' => 'ra', 'customer_dr' => null, 'pcs_claimed' => 1]);
        $this->review($as, $ra, ['action' => 'approve', 'from' => 'filed', 'amount' => '60'])->assertUnprocessable()->assertJsonPath('confirm', true)
            ->assertJsonPath('message', 'BOS has no amount for this delivery, and ₱60.00 is a lot for 1 pc. Approve it anyway?');
        $this->review($as, $ra, ['action' => 'approve', 'from' => 'filed', 'amount' => '60', 'confirmed' => true])->assertOk();
    }

    /** QA-13: the question comes last. Saying yes gets nobody past a rule, and it is not asked about a request they cannot approve. */
    public function test_confirming_skips_only_the_question(): void
    {
        $as = $this->staff('account_specialist');
        $lg = $this->staff('logistics');
        $admin = $this->staff('admin');
        $this->holder('MADBDR0000004902', 'MAD004902');
        $own = $this->make('endorsed', null, ['endorsed_by' => $admin->id]);
        $vouchered = $this->make('endorsed', null, ['dr_no' => 'MADBDR0000004902', 'customer_dr' => 'MAD004902']);
        $claim = $this->make('filed', $as);
        $import = $this->make('endorsed', null, ['source' => 'import', 'customer_dr' => null]);

        foreach ([false, true] as $yes) {
            $body = ['action' => 'approve', 'amount' => '9000', 'confirmed' => $yes];
            $this->review($admin, $own, $body)->assertForbidden()->assertJsonMissingPath('confirm');
            $this->review($lg, $vouchered, $body)->assertStatus(409)->assertJsonMissingPath('confirm');
            $this->review($lg, $import, $body)->assertStatus(409)->assertJsonMissingPath('confirm');
            $this->review($as, $claim, [...$body, 'from' => 'filed'])->assertUnprocessable()->assertJsonMissingPath('confirm');
        }
        $this->assertSame(0, RequestEvent::count());
    }

    public function test_approving_on_a_cold_settings_cache_asks_for_a_reload_and_changes_nothing(): void
    {
        $lg = $this->staff('logistics');
        $r = $this->make('endorsed');
        SettingRules::forget();

        $this->review($lg, $r, ['action' => 'approve', 'amount' => '50'])->assertStatus(409)->assertJsonPath('message', 'Reload the page and try again.');
        $this->assertSame('endorsed', $r->refresh()->stage);
    }

    public function test_logistics_sends_it_back_with_remarks_and_the_endorser_is_kept(): void
    {
        $as = $this->staff('account_specialist');
        $lg = $this->staff('logistics');
        $r = $this->make('endorsed', $as, ['endorsed_by' => $as->id]);

        $this->review($lg, $r, ['action' => 'send_back'], 1)->assertUnprocessable()->assertJsonValidationErrors('remarks');
        $this->review($lg, $r, ['action' => 'send_back', 'remarks' => 'BOS shows 8 pcs.'])->assertOk()->assertJsonPath('request.stage', 'filed');

        $r->refresh();
        $this->assertSame(['filed', 'BOS shows 8 pcs.', $as->id], [$r->stage, $r->remarks, $r->endorsed_by]);
        $e = RequestEvent::sole();
        $this->assertSame(['sent_back', 'endorsed', 'filed', 'BOS shows 8 pcs.'], [$e->action, $e->from_stage, $e->to_stage, $e->note]);
    }

    public function test_whoever_endorsed_it_cannot_approve_it_but_another_person_can(): void
    {
        $admin = $this->staff('admin');
        $lg = $this->staff('logistics');
        $r = $this->make('endorsed', null, ['endorsed_by' => $admin->id]);

        $this->review($admin, $r, ['action' => 'approve', 'amount' => '50'])->assertForbidden();
        $this->assertSame(['endorsed', 0], [$r->refresh()->stage, RequestEvent::count()]);

        $this->review($lg, $r, ['action' => 'approve', 'amount' => '50'])->assertOk();
        $this->assertSame('approved', $r->refresh()->stage);
    }

    public function test_an_action_from_the_wrong_stage_is_a_409_and_changes_nothing(): void
    {
        $as = $this->staff('account_specialist');
        $lg = $this->staff('logistics');
        $filed = $this->make('filed', $as);
        $endorsed = $this->make('endorsed', $as);

        $this->review($as, $endorsed, ['action' => 'endorse'])->assertStatus(409);      // not at that step
        $this->review($lg, $filed, ['action' => 'approve', 'amount' => '5'])->assertStatus(409);
        $this->review($as, $filed, ['action' => 'endorse'])->assertOk();
        $this->review($as, $filed, ['action' => 'endorse'])->assertStatus(409);         // a second click
        $this->assertSame(1, RequestEvent::count());
    }

    public function test_permissions_decide_who_may_act(): void
    {
        $as = $this->staff('account_specialist');
        $lg = $this->staff('logistics');
        $filed = $this->make('filed', $as);

        $this->review($lg, $filed, ['action' => 'endorse'], 1)->assertForbidden();      // Logistics does not verify
        $this->review($lg, $filed, ['action' => 'return', 'reason' => 'attachment'], 1)->assertForbidden();
        $this->review($as, $filed, ['action' => 'bogus'], 1)->assertUnprocessable();
        $this->assertSame(0, RequestEvent::count());
    }

    public function test_an_account_specialist_only_acts_on_their_own_requests(): void
    {
        $mine = $this->staff('account_specialist');
        $other = $this->staff('account_specialist');
        $theirs = $this->make('filed', $other);
        $unassigned = $this->make('filed');

        $this->review($mine, $theirs, ['action' => 'endorse'])->assertNotFound();
        $this->review($mine, $unassigned, ['action' => 'endorse'])->assertNotFound();
        $this->review($this->staff('admin'), $unassigned, ['action' => 'endorse'])->assertOk(); // Admin sees all
        $this->assertSame(['filed', 'endorsed'], [$theirs->refresh()->stage, $unassigned->refresh()->stage]);
    }

    public function test_a_guest_and_a_missing_request(): void
    {
        $this->postJson('/api/requests/1/review', ['action' => 'endorse'])->assertUnauthorized();
        $this->review($this->staff('admin'), new VoucherRequest(['id' => 999]), ['action' => 'endorse'])->assertNotFound();
    }

    public function test_a_claim_is_returned_only_for_a_duplicate_or_a_wrong_attachment(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->make('filed', $as);

        $this->review($as, $r, ['action' => 'return', 'remarks' => 'The quantity is wrong.'], 1)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->review($as, $r, ['action' => 'return', 'reason' => 'quantity'], 1)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->review($as, $r, ['action' => 'return', 'reason' => 'duplicate'])->assertOk();

        $this->assertSame('Duplicate SI Number', $r->refresh()->remarks); // the old app's words
    }

    public function test_an_endorsed_claim_is_decided_by_logistics_alone(): void
    {
        $as = $this->staff('account_specialist');
        $lg = $this->staff('logistics');
        $r = $this->make('endorsed', $as, ['endorsed_by' => $this->staff('admin')->id]); // not this specialist's own endorsement

        foreach (['approve' => ['amount' => '5.00'], 'send_back' => ['remarks' => 'No.'], 'reject' => ['from' => 'endorsed', 'remarks' => 'No.']] as $action => $extra) {
            $this->review($as, $r, ['action' => $action, ...$extra], 1)->assertForbidden();
        }
        // Logistics disapproves an endorsed claim, and closes nothing else
        $this->review($lg, $this->make('filed', $as), ['action' => 'reject', 'from' => 'filed', 'remarks' => 'No.'], 1)->assertForbidden();
        $this->review($lg, $r, ['action' => 'reject', 'from' => 'endorsed', 'remarks' => 'Not on the DR.'])->assertOk()->assertJsonPath('request.stage', 'rejected');
        $this->review($lg, $r, ['action' => 'reopen'], 1)->assertForbidden();
    }

    public function test_the_detail_lists_what_this_person_may_do(): void
    {
        $as = $this->staff('account_specialist');
        $lg = $this->staff('logistics');
        $admin = $this->staff('admin');
        $filed = $this->make('filed', $as);
        $endorsed = $this->make('endorsed', $as, ['endorsed_by' => $admin->id]);

        $actions = fn (User $u, VoucherRequest $r) => $this->assertMaxQueries(3, fn () => $this->acting($u)->getJson("/api/requests/{$r->id}")->assertOk()->json());

        $this->assertSame(['endorse', 'return', 'edit'], $actions($as, $filed)['request']['actions']);
        $this->assertSame([], $actions($lg, $filed)['request']['actions']);
        $this->assertSame(['approve', 'send_back', 'reject'], $actions($lg, $endorsed)['request']['actions']); // reject is Disapprove
        $this->assertSame([], $actions($as, $endorsed)['request']['actions']); // never the account specialist's to decide
        $mine = $actions($admin, $endorsed)['request'];
        $this->assertSame(['send_back', 'reject'], $mine['actions']); // the endorser cannot approve
        $this->assertTrue($mine['you_endorsed']);
        $this->assertFalse($actions($lg, $endorsed)['request']['you_endorsed']);
    }

    public function test_an_admin_rejects_with_a_reason_from_filed_returned_or_endorsed_and_reopens_it(): void
    {
        $admin = $this->staff('admin');
        foreach (['filed', 'returned', 'endorsed'] as $stage) {
            $r = $this->make($stage);

            $this->review($admin, $r, ['action' => 'reject', 'from' => $stage], 1)->assertUnprocessable()->assertJsonValidationErrors('remarks');
            $this->review($admin, $r, ['action' => 'reject', 'from' => $stage, 'remarks' => ' Not their delivery. '])->assertOk()->assertJsonPath('request.stage', 'rejected');

            $r->refresh();
            $this->assertSame(['rejected', 'Not their delivery.'], [$r->stage, $r->remarks]);
            $e = RequestEvent::where('request_id', $r->id)->sole();
            $this->assertSame(['rejected', $stage, 'rejected', 'Not their delivery.'], [$e->action, $e->from_stage, $e->to_stage, $e->note]);
        }

        $r = VoucherRequest::first();
        $this->review($admin, $r, ['action' => 'reopen'])->assertOk()->assertJsonPath('request.stage', 'filed');
        $r->refresh();
        $this->assertSame(['filed', null], [$r->stage, $r->remarks]);
        $this->assertSame(['rejected', 'reopened'], RequestEvent::where('request_id', $r->id)->orderBy('id')->pluck('action')->all());
    }

    public function test_an_admin_rejects_an_approved_request_while_its_voucher_has_failed_and_the_delivery_is_free(): void
    {
        $admin = $this->staff('admin');
        $r = $this->make('approved', over: ['approved_by' => $admin->id, 'approved_at' => now(), 'amount_approved' => '660.00']);
        $v = Voucher::create(['request_id' => $r->id, 'customer_id' => $r->customer_id, 'dr_no' => $r->dr_no, 'code' => 'DR000001', 'amount' => '660.00',
            'status' => 'pending', 'error' => 'Shopify answered HTTP 500.']);
        $no = ['action' => 'reject', 'from' => 'approved', 'remarks' => 'Not a customer of ours.'];
        $seen = fn (User $u) => $this->assertMaxQueries(3, fn () => $this->acting($u)->getJson("/api/requests/{$r->id}")->assertOk()->json('request'));

        // the job is on it right now: only one of the two may win
        $this->assertSame([], $seen($admin)['actions']);
        $this->review($admin, $r, $no)->assertStatus(409);
        $v->update(['status' => 'failed']);
        $this->review($this->staff('logistics'), $r, $no, 1)->assertForbidden();
        $this->assertSame([['reject'], ['why' => 'Shopify answered HTTP 500.', 'again' => true]], [$seen($admin)['actions'], $seen($admin)['no_voucher']]);

        $this->review($admin, $r, $no, 4)->assertOk()->assertJsonPath('request.stage', 'rejected'); // 3, and the failed voucher after the response

        $r->refresh();
        $this->assertSame(['rejected', null, null, null, null], [$r->stage, $r->customer_dr, $r->approved_by, $r->approved_at, $r->amount_approved]);
        $this->assertSame(0, Voucher::count());
        $this->assertNull($seen($admin)['no_voucher']);
        $this->assertSame(['rejected', 'approved', 'rejected'], RequestEvent::where('request_id', $r->id)->get(['action', 'from_stage', 'to_stage'])->map->only('action', 'from_stage', 'to_stage')->map(fn ($e) => array_values($e))->sole());
        $this->assertSame('0.00', $this->acting($admin)->getJson('/api/dashboard/vouchers')->assertOk()->json('approved.amt')); // no longer in the approved total
    }

    public function test_nothing_approved_or_later_is_rejected_and_a_stale_stage_is_refused(): void
    {
        $admin = $this->staff('admin');
        $approved = $this->make('approved');
        $filed = $this->make('filed');

        $this->review($admin, $approved, ['action' => 'reject', 'from' => 'approved', 'remarks' => 'x'])->assertStatus(409); // its voucher is on the way
        $this->review($admin, $this->make('issued'), ['action' => 'reject', 'from' => 'issued', 'remarks' => 'x'], 1)->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->review($admin, $approved, ['action' => 'reject', 'from' => 'filed', 'remarks' => 'x'])->assertStatus(409); // it is not filed
        $this->review($admin, $filed, ['action' => 'reopen'])->assertStatus(409); // only a rejected one is reopened
        $this->assertSame(['approved', 'filed', 0], [$approved->refresh()->stage, $filed->refresh()->stage, RequestEvent::count()]);
    }

    public function test_only_the_close_permission_rejects_or_reopens_and_admin_has_it_by_default(): void
    {
        $r = $this->make('filed');
        foreach (['account_specialist', 'logistics'] as $role) {
            $this->review($this->staff($role), $r, ['action' => 'reject', 'from' => 'filed', 'remarks' => 'x'], 1)->assertForbidden();
        }
        $this->assertTrue($this->staff('admin')->hasPermission('requests.close'));
        $this->assertFalse($this->staff('account_specialist')->hasPermission('requests.close'));
        $this->assertSame('filed', $r->refresh()->stage);
    }

    public function test_the_detail_offers_reject_reopen_and_fix(): void
    {
        $as = $this->staff('account_specialist');
        $admin = $this->staff('admin');
        $returned = $this->make('returned', $as);
        $rejected = $this->make('rejected', $as);

        $actions = fn (User $u, VoucherRequest $r) => $this->assertMaxQueries(3, fn () => $this->acting($u)->getJson("/api/requests/{$r->id}")->assertOk()->json('request'));

        $this->assertSame(['fix'], $actions($as, $returned)['actions']);
        $this->assertSame(['reject', 'fix'], $actions($admin, $returned)['actions']);
        $this->assertSame(['reopen'], $actions($admin, $rejected)['actions']);
        $this->assertSame([], $actions($as, $rejected)['actions']);
        $this->assertSame([$returned->issue_type_id, $as->id], [$actions($as, $returned)['issue_id'], $actions($as, $returned)['specialist_id']]);
    }

    public function test_the_reasons_are_the_active_ones(): void
    {
        $as = $this->staff('account_specialist');
        ReturnReason::where('code', 'no_delivery')->update(['is_active' => false]);
        ReturnReason::forgetCached();

        $acting = $this->acting($as);
        $reasons = $this->assertMaxQueries(3, fn () => $acting->getJson('/api/requests/reasons')->assertOk()->json('reasons'));

        $this->assertCount(6, $reasons);
        $this->assertContains('The photo is blurred. Please send a clearer one.', $reasons);
    }
}
