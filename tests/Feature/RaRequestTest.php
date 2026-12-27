<?php

namespace Tests\Feature;

use App\Jobs\CheckDrInErp;
use App\Jobs\CoverRaRequests;
use App\Models\Customer;
use App\Models\IssueType;
use App\Models\Role;
use App\Models\User;
use App\Models\VoucherRequest;
use App\Support\SettingRules;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\ReturnReasonSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Slice 10: POST /api/ra/requests (10a) and "Covered" (10b). */
class RaRequestTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        config(['ra.api_key' => 'secret-key']);
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class, ReturnReasonSeeder::class, SettingSeeder::class]);
        IssueType::cached(); // warm, like a real request
        SettingRules::all();
        Role::cached(Role::where('code', 'account_specialist')->value('id'));
    }

    private function body(array $over = []): array
    {
        return [
            'ra_no' => 'RA-2040', 'order_reference' => 'CRS45168', 'dr_no' => 'MADBDR0000037690', 'delivery_date' => '12/18/2026',
            'qty' => 71, 'email' => 'Maria@Example.com', ...$over,
        ];
    }

    private function send(array $body, int $queries = 3, string $key = 'secret-key')
    {
        return $this->assertMaxQueries($queries, fn () => $this->withHeader('Authorization', "Bearer {$key}")->postJson('/api/ra/requests', $body));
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

    private function claim(string $dr, int $pcs, string $stage = 'filed'): VoucherRequest
    {
        $this->n++;
        $c = Customer::firstOrCreate(['email' => 'maria@example.com'], ['name' => 'Maria']);

        return VoucherRequest::create([
            'ticket_no' => "RTV-1-{$this->n}", 'customer_id' => $c->id, 'dr_no' => $dr, 'customer_dr' => $dr, 'shopify_order_name' => 'CRS1',
            'dr_date' => '2026-12-18', 'pcs_claimed' => $pcs, 'source' => 'customer', 'stage' => $stage,
            'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'),
        ]);
    }

    private function ra(array $over = []): VoucherRequest
    {
        $this->send($this->body($over))->assertSuccessful();

        return VoucherRequest::where('ra_no', $over['ra_no'] ?? 'RA-2040')->firstOrFail();
    }

    // ---- 10a ----

    public function test_the_key_is_required(): void
    {
        $this->send($this->body(), 3, 'wrong')->assertUnauthorized();
        $this->postJson('/api/ra/requests', $this->body())->assertUnauthorized();
        config(['ra.api_key' => '']);
        $this->send($this->body(), 3, '')->assertStatus(503);
        $this->assertSame(0, VoucherRequest::count());
    }

    public function test_it_files_an_ra_request_for_the_customer_in_three_queries(): void
    {
        $this->send($this->body(['customer_no' => 'C-100']))->assertCreated()
            ->assertJsonPath('request.ticket_no', 'RTV-45168-37690-RA')->assertJsonPath('request.created', true);

        $r = VoucherRequest::firstOrFail();
        $this->assertSame(['ra', 'filed', 71, 'MADBDR0000037690', 'CRS45168', '2026-12-18', null, null, 'RA-2040'],
            [$r->source, $r->stage, $r->pcs_claimed, $r->dr_no, $r->shopify_order_name, $r->dr_date->toDateString(), $r->account_specialist_id, $r->customer_dr, $r->ra_no]);
        $this->assertSame('returned_breakages', IssueType::find($r->issue_type_id)->code);
        $this->assertSame('maria@example.com', Customer::findOrFail($r->customer_id)->email);
        $event = DB::table('request_events')->where('request_id', $r->id)->first();
        $this->assertSame(['filed', 'system'], [$event->action, $event->actor_type]);
        $this->assertSame('C-100', json_decode($event->meta, true)['customer_no']);
    }

    public function test_a_customer_from_the_shopify_list_keeps_their_name_and_a_known_as_email_assigns_it(): void
    {
        $c = Customer::create(['email' => 'maria@example.com', 'name' => 'Maria Santos', 'shopify_customer_id' => '123']);
        $as = $this->staff('account_specialist');

        $this->send($this->body(['delivery_date' => '2026-12-18', 'account_specialist_email' => strtoupper($as->email)]))->assertCreated();

        $r = VoucherRequest::firstOrFail();
        $this->assertSame([$c->id, $as->id], [$r->customer_id, $r->account_specialist_id]);
        $this->assertSame('Maria Santos', $c->fresh()->name);
        $this->assertSame(1, Customer::count());
    }

    /** QA-11: like an unknown email, one of somebody who cannot verify leaves it to every account specialist. */
    public function test_an_email_of_somebody_who_cannot_verify_assigns_nobody(): void
    {
        $off = $this->staff('account_specialist');
        $off->forceFill(['is_active' => false])->save();
        foreach ([$this->staff('logistics')->email, $off->email, 'nobody@example.com'] as $i => $email) {
            $r = $this->ra(['ra_no' => "RA-30{$i}", 'dr_no' => "MADBDR000003800{$i}", 'account_specialist_email' => $email]);
            $this->assertNull($r->account_specialist_id, $email);
        }
        $this->assertSame(3, $this->acting($this->staff('account_specialist'))->getJson('/api/requests')->json('total'));
    }

    public function test_the_same_ra_number_or_the_same_order_and_dr_again_creates_nothing(): void
    {
        $this->send($this->body())->assertCreated();
        $this->send($this->body())->assertOk()->assertJsonPath('request.ticket_no', 'RTV-45168-37690-RA')->assertJsonPath('request.created', false);
        $this->send($this->body(['ra_no' => 'RA-2099']))->assertOk()->assertJsonPath('request.created', false); // same order and DR, new RA number

        $this->assertSame(1, VoucherRequest::count());
        $this->assertSame(1, DB::table('request_events')->count());
    }

    public function test_bad_input_is_refused(): void
    {
        $this->send($this->body(['email' => 'nope']))->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->send($this->body(['qty' => 0]))->assertUnprocessable()->assertJsonValidationErrors('qty');
        $this->send($this->body(['delivery_date' => 'soon']))->assertUnprocessable()->assertJsonValidationErrors('delivery_date');
        $this->send($this->body(['dr_no' => 'NODIGITS']))->assertUnprocessable();
        $this->send(['ra_no' => 'RA-1'])->assertUnprocessable()->assertJsonValidationErrors(['dr_no', 'email', 'order_reference']);
        $this->assertSame(0, VoucherRequest::count());
    }

    public function test_an_unassigned_ra_request_is_seen_by_every_as_but_one_assigned_to_another_is_not(): void
    {
        $mine = $this->staff('account_specialist');
        $other = $this->staff('account_specialist');
        $open = $this->ra();
        $taken = $this->ra(['ra_no' => 'RA-2041', 'dr_no' => 'MADBDR0000037691', 'account_specialist_email' => $other->email]);
        $claim = $this->claim('DR9', 5); // a customer claim nobody owns stays hidden from an AS

        $list = $this->assertMaxQueries(3, fn () => $this->acting($mine)->getJson('/api/requests'))->assertOk();
        $this->assertSame([$open->id], array_column($list->json('items'), 'id'));
        $this->assertSame(1, $list->json('total'));
        $this->assertMaxQueries(3, fn () => $this->acting($mine)->getJson("/api/requests/{$open->id}"))->assertOk()->assertJsonPath('request.source', 'ra');
        $this->assertMaxQueries(3, fn () => $this->acting($mine)->getJson("/api/requests/{$open->id}/history"))->assertOk();
        $this->acting($mine)->getJson("/api/requests/{$taken->id}")->assertNotFound();
        $this->acting($mine)->getJson("/api/requests/{$claim->id}")->assertNotFound();
        $this->acting($this->staff('logistics'))->getJson("/api/requests/{$taken->id}")->assertOk();
    }

    public function test_the_bos_check_never_auto_approves_an_ra_request(): void
    {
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
        DB::connection('erp')->table('net_delivered')->insert(['dr_no' => 'MADBDR0000037690', 'dr_cust_no' => 'C1', 'dr_item_code' => 'X', 'dr_unit_price' => 1,
            'dr_net_qty' => 100, 'dr_net_pcs' => 100, 'dr_ret_qty' => 71, 'dr_ret_pcs' => 71, 'dr_ret_amount' => '71', 'dr_received_date' => '2026-12-18']);
        $r = $this->ra();

        (new CheckDrInErp)->handle();

        $r->refresh();
        $this->assertSame(['filed', 'ok', '71.00'], [$r->stage, $r->erp_status, $r->amount_computed]);
    }

    public function test_the_as_approves_an_ra_request_alone_and_cannot_endorse_it(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->ra();

        $actions = $this->acting($as)->getJson("/api/requests/{$r->id}")->json('request.actions');
        $this->assertContains('approve', $actions);
        $this->assertNotContains('endorse', $actions);

        $this->assertMaxQueries(3, fn () => $this->acting($as)->postJson("/api/requests/{$r->id}/review", ['action' => 'endorse']))->assertUnprocessable();
        $this->assertMaxQueries(3, fn () => $this->acting($as)->postJson("/api/requests/{$r->id}/review", ['action' => 'approve', 'from' => 'filed', 'amount' => '120.50']))
            ->assertOk()->assertJsonPath('request.stage', 'approved');
        $this->assertSame(['approved', $as->id], [$r->fresh()->stage, $r->fresh()->approved_by]);
    }

    public function test_a_customer_claim_cannot_be_approved_from_filed(): void
    {
        $as = $this->staff('account_specialist');
        $c = $this->claim('DR5', 3);
        $c->update(['account_specialist_id' => $as->id]);

        $this->assertNotContains('approve', $this->acting($as)->getJson("/api/requests/{$c->id}")->json('request.actions'));
        $this->acting($as)->postJson("/api/requests/{$c->id}/review", ['action' => 'approve', 'from' => 'filed', 'amount' => '10'])->assertUnprocessable();
        $this->assertSame('filed', $c->fresh()->stage);
    }

    // ---- 10b ----

    public function test_an_open_ra_request_is_covered_by_a_claim_with_the_same_pieces(): void
    {
        $r = $this->ra();
        $c = $this->claim('MADBDR0000037690', 71);

        (new CoverRaRequests)->handle();

        $r->refresh();
        $this->assertSame(['covered', $c->id], [$r->stage, $r->covered_by_id]);
        $this->assertSame('filed', $c->fresh()->stage);
        $event = DB::table('request_events')->where('request_id', $r->id)->where('action', 'covered')->first();
        $this->assertStringContainsString($c->ticket_no, $event->note);

        (new CoverRaRequests)->handle(); // a second run changes nothing
        $this->assertSame(1, DB::table('request_events')->where('action', 'covered')->count());
    }

    /** QA-07: a claim that does not hold its delivery may be on somebody else's DR, so it never closes the RA request by itself. */
    public function test_an_unproven_claim_never_covers_an_ra_request(): void
    {
        $r = $this->ra();
        $c = $this->claim('MADBDR0000037690', 71);
        $c->forceFill(['customer_dr' => null, 'dr_key' => 'MAD037690'])->save();

        (new CoverRaRequests)->handle();
        $this->assertSame(['filed', 'filed'], [$r->refresh()->stage, $c->refresh()->stage]);

        $c->forceFill(['customer_dr' => 'MAD037690'])->save(); // endorsed: it holds the delivery now
        (new CoverRaRequests)->handle();
        $this->assertSame(['covered', $c->id], [$r->refresh()->stage, $r->covered_by_id]);
    }

    public function test_different_pieces_leave_both_open_for_the_as(): void
    {
        $r = $this->ra();
        $c = $this->claim('MADBDR0000037690', 30);

        (new CoverRaRequests)->handle();

        $this->assertSame(['filed', 'filed'], [$r->fresh()->stage, $c->fresh()->stage]);
    }

    public function test_a_claim_with_a_voucher_covers_the_ra_request_and_an_approved_ra_request_covers_a_claim(): void
    {
        $r1 = $this->ra();
        $this->claim('MADBDR0000037690', 30, 'issued');
        $r2 = $this->ra(['ra_no' => 'RA-2', 'dr_no' => 'MADBDR0000037700']);
        $r2->update(['stage' => 'approved']);
        $c2 = $this->claim('MADBDR0000037700', 5);

        (new CoverRaRequests)->handle();

        $this->assertSame('covered', $r1->fresh()->stage);
        $this->assertSame(['covered', $r2->id], [$c2->fresh()->stage, $c2->fresh()->covered_by_id]);
        $this->assertSame('approved', $r2->fresh()->stage);
    }

    public function test_the_job_is_one_query_when_idle_and_is_on_the_schedule(): void
    {
        $this->assertMaxQueries(1, fn () => (new CoverRaRequests)->handle());
        $this->assertTrue(collect(Schedule::events())->contains(fn ($e) => str_contains((string) $e->description, 'cover-ra-requests')));
    }

    public function test_the_as_covers_the_other_request_by_hand_and_the_screen_shows_the_pair(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->ra();
        $c = $this->claim('MADBDR0000037690', 30);
        $c->update(['account_specialist_id' => $as->id]);

        $detail = $this->assertMaxQueries(3, fn () => $this->acting($as)->getJson("/api/requests/{$r->id}"))->assertOk();
        $this->assertSame(['id' => $c->id, 'ticket' => $c->ticket_no, 'stage' => 'filed', 'status' => 'To verify', 'pcs' => 30, 'source' => 'customer', 'other_customer' => false], $detail->json('request.other'));
        $this->assertContains('cover', $detail->json('request.actions'));

        $this->assertMaxQueries(3, fn () => $this->acting($as)->postJson("/api/requests/{$r->id}/cover", ['other' => $c->id]))
            ->assertOk()->assertJsonPath('request.stage', 'covered');

        $c->refresh();
        $this->assertSame(['covered', $r->id], [$c->stage, $c->covered_by_id]);
        $this->assertSame($as->id, DB::table('request_events')->where('request_id', $c->id)->where('action', 'covered')->value('actor_id'));
        $closed = $this->assertMaxQueries(3, fn () => $this->acting($as)->getJson("/api/requests/{$c->id}"))->assertOk();
        $this->assertSame(['id' => $r->id, 'ticket' => $r->ticket_no], $closed->json('request.covered_by'));
        $this->assertNotContains('cover', $this->acting($as)->getJson("/api/requests/{$r->id}")->json('request.actions'));
    }

    public function test_cover_refuses_requests_that_are_not_a_pair_or_not_open_or_not_visible(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->ra();
        $c = $this->claim('MADBDR0000037690', 30);
        $other = $this->claim('DR77', 3);
        $mine = $this->staff('account_specialist');
        $c->update(['account_specialist_id' => $this->staff('account_specialist')->id]); // someone else's claim

        $call = fn (User $u, int $keep, int $close) => $this->assertMaxQueries(3, fn () => $this->acting($u)->postJson("/api/requests/{$keep}/cover", ['other' => $close]));
        $call($mine, $r->id, $other->id)->assertStatus(409); // a different DR
        $call($mine, $r->id, $r->id)->assertStatus(409);     // itself
        $call($mine, $r->id, $c->id)->assertStatus(409);     // not visible to this AS
        $this->acting($this->staff('logistics'))->postJson("/api/requests/{$r->id}/cover", ['other' => $c->id])->assertForbidden(); // no requests.endorse
        $c->update(['stage' => 'issued']);
        $call($this->staff('admin'), $r->id, $c->id)->assertStatus(409); // already past the open stages
        $this->assertSame('filed', $r->fresh()->stage);
        unset($as);
    }
}
