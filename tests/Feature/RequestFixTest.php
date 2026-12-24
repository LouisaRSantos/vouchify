<?php

namespace Tests\Feature;

use App\Jobs\CheckDrInErp;
use App\Models\Customer;
use App\Models\CustomerBosCode;
use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherRequest;
use App\Support\VoucherCode;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** POST /api/requests/{id}/fix: staff correct a returned request for the customer and send it again. */
class RequestFixTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class, SettingSeeder::class]);
        IssueType::cached();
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

    private function returned(?User $specialist = null, array $over = []): VoucherRequest
    {
        $this->n++;
        $c = Customer::firstOrCreate(['email' => "c{$this->n}@example.com"], ['name' => "Customer {$this->n}"]);

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-{$this->n}-1", 'customer_id' => $c->id, 'dr_no' => "MADBDR000000{$this->n}", 'customer_dr' => VoucherCode::key("MADBDR000000{$this->n}"),
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-01', 'issue_type_id' => IssueType::where('code', 'wrong_sku_delivered')->value('id'),
            'pcs_claimed' => 10, 'source' => 'customer', 'stage' => 'returned', 'account_specialist_id' => $specialist?->id,
            'remarks' => 'The DR number can\'t be read.', 'endorsed_by' => $specialist?->id, 'erp_status' => 'no_data', ...$over,
        ]));
    }

    private function body(VoucherRequest $r, array $over = []): array
    {
        return [
            'customer_id' => $r->customer_id, 'order_reference' => 'CRS99', 'dr_no' => ' madbdr 0000099 ', 'dr_date' => '2026-12-05',
            'issue_type_id' => IssueType::where('code', 'un_served')->value('id'), 'pcs_claimed' => 12,
            'account_specialist_id' => $r->account_specialist_id, 'notes' => ' two trays short ', ...$over,
        ];
    }

    private function fix(User $user, VoucherRequest $r, array $body, int $queries = 3)
    {
        $acting = $this->acting($user);

        return $this->assertMaxQueries($queries, fn () => $acting->postJson("/api/requests/{$r->id}/fix", $body));
    }

    public function test_a_fixed_request_goes_back_to_filed_with_the_new_values_and_the_same_ticket(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->returned($as);

        $this->fix($as, $r, $this->body($r))->assertOk()->assertJsonPath('request.stage', 'filed');

        $r->refresh();
        $this->assertSame(['filed', 'RTV-'.$this->n.'-1', 'MADBDR0000099', 'CRS99', 12, 'two trays short'], [$r->stage, $r->ticket_no, $r->dr_no, $r->shopify_order_name, $r->pcs_claimed, $r->notes]);
        $this->assertSame('MAD000099', $r->customer_dr); // the delivery's key (QA-04)
        $this->assertSame(['2026-12-05', null, null, null, 'pending', false], [$r->dr_date->toDateString(), $r->remarks, $r->endorsed_by, $r->endorsed_at, $r->erp_status, $r->auto_validated]);
        $e = RequestEvent::sole();
        $this->assertSame(['fixed', 'staff', $as->id, 'returned', 'filed'], [$e->action, $e->actor_type, $e->actor_id, $e->from_stage, $e->to_stage]);
        $this->assertSame('MADBDR0000099', $e->meta['now']['dr_no']);
    }

    public function test_the_checks_are_the_same_as_filing(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->returned($as);

        $this->fix($as, $r, $this->body($r, ['pcs_claimed' => 0]), 1)->assertUnprocessable()->assertJsonValidationErrors('pcs_claimed');
        $this->fix($as, $r, $this->body($r, ['pcs_claimed' => 3001]), 1)->assertUnprocessable()->assertJsonPath('errors.pcs_claimed.0', 'One request can have at most 3,000 pcs.');
        $this->fix($as, $r, $this->body($r, ['dr_no' => 'NODIGITS']), 1)->assertUnprocessable();
        $this->fix($as, $r, $this->body($r, ['issue_type_id' => IssueType::where('code', 'others')->value('id'), 'notes' => '']), 1)->assertUnprocessable();
        $this->assertSame(['returned', 0], [$r->refresh()->stage, RequestEvent::count()]);
    }

    public function test_a_dr_that_is_already_filed_is_refused_with_its_ticket(): void
    {
        $as = $this->staff('account_specialist');
        $other = $this->returned($as);
        $r = $this->returned($as);

        $this->fix($as, $r, $this->body($r, ['dr_no' => $other->dr_no]))->assertUnprocessable()->assertJsonPath('message', "Already filed, see {$other->ticket_no}.");
        $this->assertSame(['returned', 0], [$r->refresh()->stage, RequestEvent::count()]);
    }

    public function test_a_fix_onto_a_dr_that_has_a_voucher_is_refused_with_its_ticket(): void
    {
        $as = $this->staff('account_specialist');
        $old = $this->returned($as, ['source' => 'import', 'customer_dr' => null, 'stage' => 'issued', 'dr_no' => '037690']);
        Voucher::create(['request_id' => $old->id, 'customer_id' => $old->customer_id, 'dr_no' => '037690', 'code' => 'MAD037690', 'amount' => '5.00', 'status' => 'active']);
        $r = $this->returned($as);

        $this->fix($as, $r, $this->body($r, ['dr_no' => 'MADBDR0000037690']))->assertUnprocessable()
            ->assertJsonPath('message', "This DR already has a voucher, see {$old->ticket_no}.");
        $this->assertSame(['returned', 0], [$r->refresh()->stage, RequestEvent::count()]);
    }

    public function test_a_fix_onto_another_spelling_of_a_filed_dr_is_already_filed(): void
    {
        $as = $this->staff('account_specialist');
        $other = $this->returned($as);
        $r = $this->returned($as);

        $this->fix($as, $r, $this->body($r, ['dr_no' => 'MADDR'.ltrim(substr($other->dr_no, 6), '0')]))->assertUnprocessable()
            ->assertJsonPath('message', "Already filed, see {$other->ticket_no}.");
    }

    public function test_an_ra_request_is_never_fixed(): void
    {
        $as = $this->staff('account_specialist');
        $ra = $this->returned($as, ['source' => 'ra', 'customer_dr' => null]); // returned before the rule (QA-06)

        $this->fix($as, $ra, $this->body($ra))->assertStatus(409)
            ->assertJsonPath('message', 'An RA request is not returned to the customer. Approve it, or ask an admin to reject it.');
        $this->assertSame(['returned', 10, 0], [$ra->refresh()->stage, $ra->pcs_claimed, RequestEvent::count()]);
    }

    /** QA-10: the specialist it had may have left since; the fix then names another. */
    public function test_a_fix_needs_a_specialist_who_can_verify(): void
    {
        $admin = $this->staff('admin');
        $left = $this->staff('account_specialist');
        $left->forceFill(['is_active' => false])->save();
        $r = $this->returned($left);

        foreach ([[null, 1], [$left->id, 3], [$this->staff('logistics')->id, 3]] as [$id, $queries]) {
            $this->fix($admin, $r, $this->body($r, ['account_specialist_id' => $id]), $queries)->assertUnprocessable()
                ->assertJsonPath('message', 'Choose the account specialist from the list.');
        }
        $this->assertSame(['returned', 0], [$r->refresh()->stage, RequestEvent::count()]);

        $new = $this->staff('account_specialist');
        $this->fix($admin, $r, $this->body($r, ['account_specialist_id' => $new->id]))->assertOk();
        $this->assertSame(['filed', $new->id], [$r->refresh()->stage, $r->account_specialist_id]);
    }

    /** QA-09: once approved it would wait for a voucher that is never made. */
    public function test_an_imported_request_is_never_fixed(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->returned($as, ['source' => 'import', 'customer_dr' => null]);

        $this->fix($as, $r, $this->body($r))->assertStatus(409)->assertJsonPath('message', 'This request came from the old sheet, so it is view only here.');
        $this->assertSame(['returned', 0], [$r->refresh()->stage, RequestEvent::count()]);
    }

    public function test_only_a_returned_request_the_person_may_see_can_be_fixed(): void
    {
        $as = $this->staff('account_specialist');
        $filed = $this->returned($as, ['stage' => 'filed']);
        $theirs = $this->returned($this->staff('account_specialist'));
        $mine = $this->returned($as);

        $this->fix($as, $filed, $this->body($filed))->assertStatus(409);
        $this->fix($as, $theirs, $this->body($theirs))->assertNotFound();
        $this->fix($as, $mine, $this->body($mine))->assertOk();
        $this->fix($as, $mine, $this->body($mine, ['order_reference' => 'CRS100']))->assertStatus(409); // already filed again
        $this->fix($this->staff('admin'), $theirs, $this->body($theirs, ['dr_no' => 'MADBDR0000077']))->assertOk();                      // Admin sees all
    }

    public function test_it_needs_the_filing_permission_and_a_signed_in_user(): void
    {
        $r = $this->returned();

        $this->postJson("/api/requests/{$r->id}/fix", $this->body($r))->assertUnauthorized();
        $this->fix($this->staff('logistics'), $r, $this->body($r), 1)->assertForbidden();
        $this->assertSame('returned', $r->refresh()->stage);
    }

    public function test_the_page_is_a_shell_for_people_who_file(): void
    {
        $r = $this->returned();
        $as = $this->staff('account_specialist');

        $acting = $this->acting($as);
        $this->assertMaxQueries(1, fn () => $acting->get("/requests/{$r->id}/fix")->assertOk()->assertSee('filing({ fix: true, mine: false })', false)->assertSee('Fix and resend'));
        $this->acting($this->staff('logistics'))->get("/requests/{$r->id}/fix")->assertForbidden();
    }

    public function test_the_check_job_reads_a_resent_claim_again_and_approves_it_when_bos_matches(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->returned($as, ['erp_status' => 'no_match']);
        $this->fix($as, $r, $this->body($r))->assertOk();
        $this->assertSame('pending', $r->refresh()->erp_status);

        Schema::connection('erp')->create('net_delivered', function ($t) {
            $t->id();
            $t->string('dr_no');
            $t->string('dr_cust_no')->nullable();
            $t->string('dr_item_code');
            $t->decimal('dr_unit_price', 18, 6)->nullable();
            $t->decimal('dr_net_qty', 18, 6)->nullable();
            $t->decimal('dr_net_pcs', 18, 6)->nullable();
            $t->decimal('dr_ret_qty', 18, 6)->nullable();
            $t->decimal('dr_ret_pcs', 18, 6)->nullable();
            $t->decimal('dr_ret_amount', 18, 6)->nullable();
            $t->date('dr_received_date')->nullable();
        });
        DB::connection('erp')->table('net_delivered')->insert([
            'dr_no' => 'MADBDR0000099', 'dr_cust_no' => 'C99', 'dr_item_code' => 'X', 'dr_unit_price' => 1, 'dr_net_qty' => 100, 'dr_net_pcs' => 100,
            'dr_ret_qty' => 12, 'dr_ret_pcs' => 12, 'dr_ret_amount' => '100', 'dr_received_date' => '2026-12-05',
        ]);
        Schema::connection('bvap')->create('vw_items_dbase', function ($t) {
            $t->string('i_bositemcode');
            $t->text('i_ebtitemdesc');
        });
        Setting::find('bos_price_check_on')->update(['value' => false]);
        CustomerBosCode::create(['customer_id' => $r->customer_id, 'bos_cust_no' => 'C99', 'confirmed_at' => now()]); // auto-approval needs a confirmed code

        (new CheckDrInErp)->handle();

        $this->assertSame(['approved', '100.00'], [$r->refresh()->stage, $r->amount_approved]);
    }
}
