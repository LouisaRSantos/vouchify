<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherRequest;
use App\Support\SettingRules;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class FilingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class]);
        IssueType::cached();
    }

    /** Signed in the way a real browser is (a user id in the session), with the role cache warm. */
    private function as(string $role, array $attributes = []): static
    {
        $roleId = Role::where('code', $role)->value('id');
        $user = User::factory()->create(['role_id' => $roleId, ...$attributes]);
        Role::cached($roleId);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function customer(string $email = 'maria@example.com'): Customer
    {
        return Customer::firstOrCreate(['email' => $email], ['name' => 'Maria Santos']);
    }

    /** A valid body for POST /api/requests. */
    private ?User $specialist = null;

    /** Somebody a request may be assigned to (QA-10); the same person all through a test. */
    private function specialist(): User
    {
        return $this->specialist ??= User::factory()->create(['role_id' => Role::where('code', 'account_specialist')->value('id')]);
    }

    private function body(array $over = []): array
    {
        return [
            'customer_id' => $this->customer()->id,
            'order_reference' => 'CRS45500',
            'dr_no' => 'MADBDR0000037690',
            'dr_date' => now()->subDay()->toDateString(),
            'issue_type_id' => IssueType::where('code', 'wrong_sku_delivered')->value('id'),
            'pcs_claimed' => 12,
            'account_specialist_id' => $this->specialist()->id,
            ...$over,
        ];
    }

    // ----- ticket number -----

    public function test_the_ticket_is_rtv_then_the_order_digits_then_the_dr_digits_without_leading_zeros(): void
    {
        $this->assertSame('RTV-45500-37690', VoucherRequest::ticketFor('CRS45500', 'MADBDR0000037690'));
        $this->assertSame('RTV-39175-4902', VoucherRequest::ticketFor('CRS39175', 'MADBDR0000004902'));
        $this->assertSame('RTV-88301-88301', VoucherRequest::ticketFor('88301', 'DR-88301'));
        $this->assertNull(VoucherRequest::ticketFor('CRS45500', 'NO-DIGITS'));
        $this->assertNull(VoucherRequest::ticketFor('CRS45500', 'MADBDR0000000000'));
        $this->assertNull(VoucherRequest::ticketFor('CRS', 'MADBDR0000037690'));
        $this->assertNull(VoucherRequest::ticketFor('CRS1234567890', 'X'.str_repeat('9', 20)), 'too long for the column');
    }

    // ----- permission -----

    public function test_filing_needs_requests_file(): void
    {
        $this->as('logistics')->getJson('/api/requests/options')->assertForbidden();
        $this->as('logistics')->postJson('/api/customers', ['name' => 'A', 'email' => 'a@example.com'])->assertForbidden();
        $this->as('logistics')->postJson('/api/requests', $this->body())->assertForbidden();
        $this->as('logistics')->get('/requests/new')->assertForbidden();
        $this->assertSame(0, VoucherRequest::count());
    }

    public function test_guests_are_turned_away(): void
    {
        $this->postJson('/api/requests', $this->body())->assertUnauthorized();
        $this->getJson('/api/requests')->assertUnauthorized();
        $this->get('/requests/new')->assertRedirect('/login');
    }

    // ----- options -----

    public function test_options_cost_two_queries_and_list_active_issue_types_and_staff_who_can_verify(): void
    {
        IssueType::where('code', 'others')->update(['is_active' => false]);
        IssueType::forgetCached();
        IssueType::cached();
        User::factory()->create(['name' => 'Paolo Reyes', 'role_id' => Role::where('code', 'account_specialist')->value('id')]);
        User::factory()->create(['name' => 'Gone', 'is_active' => false, 'role_id' => Role::where('code', 'account_specialist')->value('id')]);
        User::factory()->create(['name' => 'Logan Logistics', 'role_id' => Role::where('code', 'logistics')->value('id')]);
        $admin = $this->as('admin');

        $response = $this->assertMaxQueries(2, fn () => $admin->getJson('/api/requests/options'));

        $response->assertOk()->assertJsonPath('today', now()->toDateString());
        $this->assertSame(['Returned breakages', 'Un-served', 'Wrong SKU delivered', 'Underweight'], array_column($response->json('issue_types'), 'name'));
        $this->assertSame(['broken', 'missing', 'other', 'other'], array_column($response->json('issue_types'), 'tray')); // the egg tray's word
        $names = array_column($response->json('specialists'), 'name');
        $this->assertContains('Paolo Reyes', $names);
        $this->assertNotContains('Gone', $names); // inactive
        $this->assertNotContains('Logan Logistics', $names); // cannot verify
    }

    // ----- customers -----

    public function test_a_new_customer_costs_three_queries_has_no_shopify_id_and_is_logged(): void
    {
        $as = $this->as('account_specialist');

        $response = $this->assertMaxQueries(3, fn () => $as->postJson('/api/customers', ['name' => '  Maria Santos ', 'email' => ' Maria@Example.COM ']));

        $response->assertCreated()->assertJsonPath('customer.email', 'maria@example.com')->assertJsonPath('customer.name', 'MARIA SANTOS');
        $row = Customer::sole();
        $this->assertNull($row->shopify_customer_id);
        $this->assertTrue($row->is_active);
        $log = ActivityLog::where('action', 'customer.created')->sole();
        $this->assertSame([$row->id, 'user'], [$log->subject_id, $log->actor_type]);
    }

    public function test_an_existing_customer_comes_back_in_three_queries_unchanged_and_unlogged(): void
    {
        $existing = $this->customer('maria@example.com');
        $as = $this->as('account_specialist');

        $response = $this->assertMaxQueries(3, fn () => $as->postJson('/api/customers', ['name' => 'Someone Else', 'email' => 'MARIA@example.com']));

        $response->assertOk()->assertJsonPath('customer.id', $existing->id)->assertJsonPath('customer.name', 'Maria Santos');
        $this->assertSame(1, Customer::count());
        $this->assertSame(0, ActivityLog::count());
    }

    public function test_a_customer_needs_a_name_and_a_real_email(): void
    {
        $as = $this->as('admin');
        $as->postJson('/api/customers', ['name' => '', 'email' => 'a@example.com'])->assertStatus(422)->assertJsonPath('errors.name.0', "Enter the customer's name.");
        $this->as('admin')->postJson('/api/customers', ['name' => 'A', 'email' => 'nope'])->assertStatus(422)->assertJsonPath('errors.email.0', 'Enter a valid email.');
        $this->assertSame(0, Customer::count());
    }

    // ----- filing -----

    /** QA-07: staff know whose delivery it is, so their claim holds it at once, whatever another customer typed. */
    public function test_staff_file_for_the_owner_although_another_customer_filed_the_same_dr(): void
    {
        $squatter = $this->customer('squatter@example.com');
        VoucherRequest::create(['ticket_no' => 'RTV-45500-37690', 'customer_id' => $squatter->id, 'dr_no' => 'MADBDR0000037690', 'dr_key' => 'MAD037690', 'shopify_order_name' => 'CRS45500',
            'dr_date' => '2026-12-18', 'issue_type_id' => IssueType::value('id'), 'pcs_claimed' => 60, 'source' => 'customer', 'stage' => 'filed']);
        $owner = $this->customer('owner@example.com');
        $body = $this->body(['customer_id' => $owner->id, 'order_reference' => 'CRS45500', 'dr_no' => 'MADBDR0000037690']);

        $admin = $this->as('admin');
        $r = $this->assertMaxQueries(3, fn () => $admin->postJson('/api/requests', $body))->assertCreated();

        $mine = VoucherRequest::findOrFail($r->json('request.id'));
        $this->assertSame(["RTV-45500-37690-{$owner->id}", 'MAD037690', $owner->id], [$mine->ticket_no, $mine->customer_dr, $mine->customer_id]);
        $this->assertDatabaseHas('request_events', ['request_id' => $mine->id, 'action' => 'filed', 'actor_type' => 'staff']);
        $this->as('admin')->postJson('/api/requests', [...$body, 'customer_id' => $squatter->id])->assertStatus(422);
    }

    public function test_a_request_is_filed_in_three_queries_with_its_ticket_and_one_event(): void
    {
        $paolo = User::factory()->create(['role_id' => Role::where('code', 'account_specialist')->value('id')]);
        $body = $this->body(['account_specialist_id' => $paolo->id, 'notes' => '  Two trays crushed  ']);
        $as = $this->as('account_specialist');

        $response = $this->assertMaxQueries(3, fn () => $as->postJson('/api/requests', $body));

        $response->assertCreated()->assertJsonPath('request.ticket_no', 'RTV-45500-37690')->assertJsonPath('request.stage', 'filed');
        $row = VoucherRequest::sole();
        $this->assertSame(['filed', 'customer', 'MAD037690', 'CRS45500', 12, 'Two trays crushed', $paolo->id], [ // customer_dr: the delivery's key (QA-04)
            $row->stage, $row->source, $row->customer_dr, $row->shopify_order_name, $row->pcs_claimed, $row->notes, $row->account_specialist_id,
        ]);
        $this->assertSame('0.00', $row->amount_computed);
        $this->assertNull($row->pcs_erp);
        $this->assertFalse($row->auto_validated);
        $event = RequestEvent::sole();
        $this->assertSame([$row->id, 'filed', 'staff', null, 'filed', 'Two trays crushed'], [$event->request_id, $event->action, $event->actor_type, $event->from_stage, $event->to_stage, $event->note]);
        $this->assertSame($body['customer_id'], $event->meta['filed_for']);
        $this->assertNotNull($event->actor_id);
    }

    public function test_a_dr_can_only_be_filed_once_even_with_other_spacing_case_or_order(): void
    {
        $body = $this->body();
        $this->as('admin')->postJson('/api/requests', $body)->assertCreated();

        $admin = $this->as('admin');
        $response = $this->assertMaxQueries(3, fn () => $admin->postJson('/api/requests', [...$body, 'dr_no' => ' madbdr0000037690 ', 'order_reference' => 'CRS45501']));

        $response->assertStatus(422)->assertJsonPath('message', 'Already filed, see RTV-45500-37690.');
        $this->assertSame(1, VoucherRequest::count());
        $this->assertSame(1, RequestEvent::count());
    }

    public function test_a_dr_stays_taken_after_its_request_is_closed(): void
    {
        $this->as('admin')->postJson('/api/requests', $this->body())->assertCreated();
        VoucherRequest::query()->update(['stage' => 'rejected']);

        $this->as('admin')->postJson('/api/requests', $this->body())->assertStatus(422)->assertJsonPath('message', 'Already filed, see RTV-45500-37690.');
    }

    public function test_a_dr_that_already_has_a_voucher_is_refused_with_the_ticket_holding_it(): void
    {
        $old = VoucherRequest::unguarded(fn () => VoucherRequest::create(['ticket_no' => 'RTV-30001-37690', 'customer_id' => $this->customer('old@example.com')->id,
            'dr_no' => 'MADBDR0000037690', 'shopify_order_name' => 'CRS30001', 'dr_date' => '2026-01-05', 'issue_type_id' => IssueType::value('id'),
            'pcs_claimed' => 3, 'source' => 'import', 'stage' => 'issued']));
        Voucher::create(['request_id' => $old->id, 'customer_id' => $old->customer_id, 'dr_no' => 'MADBDR0000037690', 'code' => 'MAD037690', 'amount' => '5.00', 'status' => 'used']);

        $admin = $this->as('admin');
        foreach (['MADBDR0000037690', 'MADBDR37690'] as $dr) { // by the DR, and by the code another spelling gives
            $body = $this->body(['dr_no' => $dr]);
            $this->assertMaxQueries(3, fn () => $admin->postJson('/api/requests', $body)
                ->assertStatus(422)->assertJsonPath('message', 'This DR already has a voucher, see RTV-30001-37690.'));
        }
        $this->assertSame(1, VoucherRequest::count());
        $this->assertSame(0, RequestEvent::count());
    }

    public function test_the_migration_keys_customer_claims_by_delivery_and_leaves_a_clash_as_typed(): void
    {
        $row = fn (string $ticket, string $dr, ?string $source = 'customer') => DB::table('voucher_requests')->insertGetId(['ticket_no' => $ticket,
            'customer_id' => $this->customer()->id, 'dr_no' => $dr, 'customer_dr' => $source === 'customer' ? $dr : null, 'shopify_order_name' => 'CRS1',
            'dr_date' => '2026-12-01', 'issue_type_id' => IssueType::value('id'), 'pcs_claimed' => 1, 'source' => $source, 'stage' => 'filed',
            'created_at' => now(), 'updated_at' => now()]);
        $old = $row('RTV-1-37690', 'MADBDR0000037690');
        $clash = $row('RTV-2-37690', 'MADBDR37690');
        $plain = $row('RTV-3-5', 'VIC5');
        $ra = $row('RTV-4-37690-RA', 'MADBDR0000037690', 'ra');

        ob_start();
        (require database_path('migrations/2026_12_24_000001_key_customer_dr_by_delivery.php'))->up();
        $said = ob_get_clean();

        $this->assertSame(['MAD037690', 'MADBDR37690', 'VIC5', null], DB::table('voucher_requests')->whereIn('id', [$old, $clash, $plain, $ra])
            ->orderBy('id')->pluck('customer_dr')->all());
        $this->assertStringContainsString('RTV-2-37690', $said);
    }

    public function test_two_drs_on_one_order_get_two_tickets(): void
    {
        $customer = $this->customer()->id;
        $this->as('admin')->postJson('/api/requests', $this->body(['customer_id' => $customer]))->assertCreated();
        $this->as('admin')->postJson('/api/requests', $this->body(['customer_id' => $customer, 'dr_no' => 'MADBDR0000037691']))
            ->assertCreated()->assertJsonPath('request.ticket_no', 'RTV-45500-37691');
    }

    public function test_bad_input_is_refused_in_three_queries_or_fewer_and_saves_nothing(): void
    {
        $others = IssueType::where('code', 'others')->value('id');
        $off = IssueType::create(['code' => 'off', 'name' => 'Off', 'is_active' => false]);
        IssueType::forgetCached();
        IssueType::cached();

        $cases = [
            'no order reference' => [['order_reference' => ''], 'order_reference'],
            'order without digits' => [['order_reference' => 'CRS'], 'order_reference'],
            'dr without digits' => [['dr_no' => 'NO-DIGITS'], null],
            'dr all zeros' => [['dr_no' => 'MADBDR0000000000'], null],
            'no dr' => [['dr_no' => ''], 'dr_no'],
            'future date' => [['dr_date' => now()->addDay()->toDateString()], 'dr_date'],
            'not a date' => [['dr_date' => '21/12/2026'], 'dr_date'],
            'zero pcs' => [['pcs_claimed' => 0], 'pcs_claimed'],
            'fractional pcs' => [['pcs_claimed' => 1.5], 'pcs_claimed'],
            'too many pcs' => [['pcs_claimed' => 3001], 'pcs_claimed'],
            'unknown issue type' => [['issue_type_id' => 999], 'issue_type_id'],
            'inactive issue type' => [['issue_type_id' => $off->id], 'issue_type_id'],
            'others without notes' => [['issue_type_id' => $others, 'notes' => '  '], null],
            'missing customer' => [['customer_id' => 9999], null],
            'missing specialist' => [['account_specialist_id' => 9999], null],
        ];

        foreach ($cases as $label => [$over, $field]) {
            $as = $this->as('admin');
            $body = $this->body($over);
            $response = $this->assertMaxQueries(3, fn () => $as->postJson('/api/requests', $body));
            $response->assertStatus(422);
            $this->assertNotEmpty($response->json('message'), $label);
            if ($field) {
                $this->assertArrayHasKey($field, $response->json('errors'), $label);
            }
        }
        $this->assertSame(0, VoucherRequest::count());
        $this->assertSame(0, RequestEvent::count());
    }

    /** QA-10: with nobody, or somebody who cannot verify, no account specialist would ever see the request. */
    /** QA-13: the most pieces is a setting; a cold cache uses the default, so filing stays in its 3 queries. */
    public function test_the_most_pieces_in_one_request_follow_the_setting(): void
    {
        $file = function (array $over) {
            $as = $this->as('admin');
            $body = $this->body($over);

            return $this->assertMaxQueries(3, fn () => $as->postJson('/api/requests', $body));
        };
        $file(['pcs_claimed' => 3001])->assertStatus(422)->assertJsonPath('errors.pcs_claimed.0', 'One request can have at most 3,000 pcs.');
        $file(['pcs_claimed' => 3000])->assertCreated();

        Setting::updateOrCreate(['key' => 'max_claim_pcs'], ['value' => 60]);
        SettingRules::forget();
        SettingRules::all();
        $file(['pcs_claimed' => 61, 'dr_no' => 'MADBDR0000037691'])->assertStatus(422)->assertJsonPath('errors.pcs_claimed.0', 'One request can have at most 60 pcs.');
        $this->as('admin')->getJson('/api/requests/options')->assertJsonPath('max_pcs', 60);
    }

    public function test_staff_must_choose_someone_who_can_verify(): void
    {
        $role = fn (string $code) => Role::where('code', $code)->value('id');
        $wrong = [
            null,
            User::factory()->create(['role_id' => $role('logistics')])->id,
            User::factory()->create(['role_id' => $role('account_specialist'), 'is_active' => false])->id,
        ];
        foreach ($wrong as $id) {
            $body = $this->body(['account_specialist_id' => $id]);
            $as = $this->as('account_specialist');
            $this->assertMaxQueries($id ? 3 : 1, fn () => $as->postJson('/api/requests', $body))
                ->assertStatus(422)->assertJsonPath('message', 'Choose the account specialist from the list.');
        }
        $this->assertSame([0, 0], [VoucherRequest::count(), RequestEvent::count()]);

        $this->as('account_specialist')->postJson('/api/requests', $this->body())->assertCreated();
        $this->assertSame($this->specialist()->id, VoucherRequest::sole()->account_specialist_id);
    }

    /** QA-24: the 180 days are for customers (MyFilingTest). */
    public function test_staff_file_a_delivery_of_any_age(): void
    {
        $this->as('account_specialist')->postJson('/api/requests', $this->body(['dr_date' => now()->subYears(2)->toDateString()]))->assertCreated();
    }

    public function test_others_with_notes_is_filed(): void
    {
        $this->as('admin')->postJson('/api/requests', $this->body(['issue_type_id' => IssueType::where('code', 'others')->value('id'), 'notes' => 'Wrong size sent']))->assertCreated();
        $this->assertSame('Wrong size sent', VoucherRequest::sole()->notes);
    }

    public function test_request_events_can_never_be_changed_or_deleted(): void
    {
        $this->as('admin')->postJson('/api/requests', $this->body())->assertCreated();
        $event = RequestEvent::sole();

        try {
            $event->update(['note' => 'x']);
            $this->fail('update should throw');
        } catch (LogicException) {
            $this->assertNull(RequestEvent::sole()->note);
        }
        $this->expectException(LogicException::class);
        $event->delete();
    }

    // ----- list -----

    public function test_the_list_is_three_queries_newest_first_ten_a_page(): void
    {
        $customer = $this->customer();
        foreach (range(1, 27) as $n) {
            VoucherRequest::create([
                'ticket_no' => "RTV-1-{$n}", 'customer_id' => $customer->id, 'dr_no' => "DR{$n}", 'customer_dr' => "DR{$n}", 'shopify_order_name' => 'CRS1',
                'dr_date' => '2026-12-01', 'issue_type_id' => IssueType::where('code', 'wrong_sku_delivered')->value('id'), 'pcs_claimed' => $n,
            ]);
        }
        $admin = $this->as('admin');

        $first = $this->assertMaxQueries(3, fn () => $admin->getJson('/api/requests'));

        $first->assertOk()->assertJsonCount(10, 'items')->assertJsonPath('pages', 3)->assertJsonPath('total', 27)->assertJsonPath('counts.all', 27)->assertJsonPath('counts.review', 27)->assertJsonPath('items.0.ticket', 'RTV-1-27');
        $this->assertSame(['Maria Santos', 'Wrong SKU delivered', 'To verify', 'filed'], [$first->json('items.0.customer'), $first->json('items.0.issue'), $first->json('items.0.status'), $first->json('items.0.stage')]);
        $second = $this->as('admin')->getJson('/api/requests?page=3');
        $second->assertJsonCount(7, 'items')->assertJsonPath('page', 3);
    }

    public function test_the_list_searches_ticket_dr_order_and_name_and_treats_percent_as_text(): void
    {
        $this->as('admin')->postJson('/api/requests', $this->body())->assertCreated();
        $second = $this->customer('juan@example.com');
        $second->update(['name' => 'Juan 100% Reyes']);
        $this->as('admin')->postJson('/api/requests', $this->body(['customer_id' => $second->id, 'dr_no' => 'VICBDR0000004363', 'order_reference' => 'CRS39175']))->assertCreated();

        foreach (['37690' => 1, 'madbdr' => 1, 'CRS39175' => 1, 'RTV-45500' => 1, 'maria' => 1, 'RTV' => 2, '100%' => 1, '%' => 1, 'zzz' => 0] as $q => $count) {
            $admin = $this->as('admin');
            $found = $this->assertMaxQueries(3, fn () => $admin->getJson('/api/requests?q='.urlencode($q)))->json('items');
            $this->assertCount($count, $found, "q={$q}");
        }
    }

    public function test_the_page_shells_are_one_query_and_carry_no_data(): void
    {
        $this->as('admin')->postJson('/api/requests', $this->body())->assertCreated();

        foreach (['/requests/new' => 'File a voucher request', '/requests' => 'Requests'] as $url => $title) {
            $admin = $this->as('admin');
            $this->assertMaxQueries(1, fn () => $admin->get($url)->assertOk()->assertSee($title)->assertDontSee('RTV-45500-37690')->assertDontSee('Maria Santos'));
        }
    }

    public function test_the_nav_gets_file_a_request_and_requests_by_permission(): void
    {
        $this->assertContains('file', $this->as('account_specialist')->getJson('/api/me')->json('pages.*.key'));
        $this->assertContains('requests', $this->as('account_specialist')->getJson('/api/me')->json('pages.*.key'));
        $this->assertNotContains('file', $this->as('logistics')->getJson('/api/me')->json('pages.*.key'));
        $this->assertTrue($this->as('admin')->getJson('/api/me')->json('find'));
    }
}
