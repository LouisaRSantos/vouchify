<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\IssueType;
use App\Models\Role;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherRequest;
use App\Support\CacheWarmer;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A customer files their own request, adds proof, and fixes a returned one (slice 33). */
class MyFilingTest extends TestCase
{
    use RefreshDatabase;

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";

    private int $n = 0;

    private User $as;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-24 10:00:00'); // a customer files at most 180 days back (QA-24), and the dates here are fixed
        $this->withoutVite();
        Storage::fake('local');
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class, SettingSeeder::class]);
        Cache::flush();
        CacheWarmer::run();
        $this->as = $this->staff('account_specialist', 'Paolo Reyes');
    }

    private function staff(string $role, string $name = 'Staff'): User
    {
        $u = User::factory()->create(['name' => $name, 'role_id' => Role::where('code', $role)->value('id')]);
        Role::cached($u->role_id);

        return $u;
    }

    private function customer(string $email = 'maria@example.com'): Customer
    {
        $c = new Customer;
        $c->forceFill(['email' => $email, 'name' => 'MARIA SANTOS', 'shopify_customer_id' => 'S'.++$this->n, 'is_active' => true, 'password' => 'secret-pass-1'])->save();

        return $c;
    }

    private function acting(Customer $c): static
    {
        app('auth')->forgetGuards();

        return $this->withSession(['login_customer_'.sha1(SessionGuard::class) => $c->id]);
    }

    // the issue type comes from the cache, so building a form inside a counted closure runs no query
    private function form(array $over = []): array
    {
        return [
            'order_reference' => 'crs45500', 'dr_no' => 'MADBDR0000037690', 'dr_date' => '2026-12-18',
            'issue_type_id' => array_column(IssueType::cached(), 'id', 'code')['un_served'], 'pcs_claimed' => 12,
            'account_specialist_id' => $this->as->id, 'notes' => '  two trays short ', ...$over,
        ];
    }

    private function req(Customer $c, array $over = []): VoucherRequest
    {
        $this->n++;

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-1-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "MADBDR000000{$this->n}", 'customer_dr' => "MADBDR000000{$this->n}",
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-18', 'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'),
            'pcs_claimed' => 5, 'source' => 'customer', 'stage' => 'returned', 'remarks' => 'Add a photo of the DR.', 'account_specialist_id' => $this->as->id, ...$over,
        ]));
    }

    /** BOS has $dr on an order of $c, so a claim of theirs on it holds the delivery (QA-07). */
    private function order(Customer $c, string $dr = 'MADBDR0000037690', string $name = 'CRS45500'): void
    {
        DB::table('orders')->insert(['shopify_order_id' => 'O'.++$this->n, 'name' => $name, 'shopify_customer_id' => $c->shopify_customer_id,
            'placed_at' => '2026-12-10 10:00:00', 'financial_status' => 'PAID', 'subtotal' => '1.00', 'discounts' => '0.00', 'total' => '1.00',
            'items' => '[]', 'shopify_updated_at' => now(), 'synced_at' => now()]);
        DB::table('order_drs')->insert(['shopify_order_name' => $name, 'dr_no' => $dr, 'delivered_value' => '1.00', 'fetched_at' => now()]);
    }

    private function revoke(string $code): void
    {
        DB::table('role_permissions')->where('role_id', Role::customerId())
            ->where('permission_id', DB::table('permissions')->where('code', $code)->value('id'))->delete();
        Cache::flush();
        CacheWarmer::run();
    }

    public function test_the_page_is_a_one_query_shell_with_no_data(): void
    {
        $c = $this->customer();

        $this->assertMaxQueries(1, fn () => $this->acting($c)->get('/file')->assertOk()->assertSee('filing(', false)->assertDontSee('MARIA SANTOS')->assertDontSee('Paolo Reyes'));
    }

    public function test_options_list_the_active_specialists_and_preselect_the_last_one(): void
    {
        $c = $this->customer();
        $other = $this->staff('account_specialist', 'Ana Cruz');
        $this->staff('logistics', 'Logan Logistics');
        User::factory()->create(['name' => 'Gone', 'is_active' => false, 'role_id' => $this->as->role_id]);
        $this->req($c, ['account_specialist_id' => $this->as->id]);
        $this->req($c, ['account_specialist_id' => $other->id]); // the newest

        $r = $this->assertMaxQueries(2, fn () => $this->acting($c)->getJson('/api/my/file/options')->assertOk());

        $names = array_column($r->json('specialists'), 'name');
        $this->assertContains('Ana Cruz', $names);
        $this->assertContains('Paolo Reyes', $names);
        $this->assertNotContains('Gone', $names);
        $this->assertNotContains('Logan Logistics', $names);
        $this->assertSame($other->id, $r->json('last'));
        $this->assertSame(['MARIA SANTOS', 'maria@example.com'], [$r->json('name'), $r->json('email')]);
        $this->assertNotEmpty($r->json('issue_types'));
        $this->assertNotContains('Breakages', array_column($r->json('issue_types'), 'name')); // turned off in the seeder
    }

    public function test_options_have_no_last_specialist_for_a_new_customer(): void
    {
        $this->acting($this->customer())->getJson('/api/my/file/options')->assertOk()->assertJsonPath('last', null);
    }

    public function test_a_customer_files_for_themselves_in_three_queries(): void
    {
        $c = $this->customer();
        $someoneElse = $this->customer('else@example.com');

        $r = $this->assertMaxQueries(3, fn () => $this->acting($c)->postJson('/api/my/requests', $this->form(['customer_id' => $someoneElse->id]))->assertCreated());

        $r->assertJsonPath('request.ticket_no', 'RTV-45500-37690')->assertJsonPath('request.stage', 'filed');
        $row = VoucherRequest::findOrFail($r->json('request.id'));
        $this->assertSame($c->id, $row->customer_id); // the body's customer_id is ignored
        $this->assertSame(['MADBDR0000037690', 'MAD037690', null, 'CRS45500', 'customer', 'filed', $this->as->id, 'two trays short', 12],
            [$row->dr_no, $row->dr_key, $row->customer_dr, $row->shopify_order_name, $row->source, $row->stage, $row->account_specialist_id, $row->notes, $row->pcs_claimed]);
        $this->assertDatabaseHas('request_events', ['request_id' => $row->id, 'action' => 'filed', 'actor_type' => 'customer', 'actor_id' => $c->id, 'to_stage' => 'filed']);
        $this->assertNotNull($row->created_at);
    }

    public function test_the_required_fields(): void
    {
        $c = $this->customer();

        $this->acting($c)->postJson('/api/my/requests', [])->assertStatus(422)
            ->assertJsonValidationErrors(['order_reference', 'dr_no', 'dr_date', 'issue_type_id', 'pcs_claimed', 'account_specialist_id'])
            ->assertJsonPath('errors.account_specialist_id.0', 'Choose your account specialist.');
        $this->acting($c)->postJson('/api/my/requests', $this->form(['issue_type_id' => IssueType::where('code', 'others')->value('id'), 'notes' => ' ']))
            ->assertStatus(422)->assertJsonPath('message', 'Describe the issue in the notes.');
        $this->acting($c)->postJson('/api/my/requests', $this->form(['issue_type_id' => IssueType::where('code', 'breakages')->value('id')]))
            ->assertStatus(422)->assertJsonValidationErrors('issue_type_id'); // turned off
        $this->acting($c)->postJson('/api/my/requests', $this->form(['pcs_claimed' => 3001]))
            ->assertStatus(422)->assertJsonPath('errors.pcs_claimed.0', 'One request can have at most 3,000 pcs.'); // QA-13
        $this->acting($c)->getJson('/api/my/file/options')->assertJsonPath('max_pcs', 3000);
        $this->assertSame(0, VoucherRequest::count());
    }

    public function test_a_customer_files_a_delivery_at_most_180_days_old(): void
    {
        $c = $this->customer();
        $this->assertSame('2026-06-27', $this->acting($c)->getJson('/api/my/file/options')->json('oldest'));

        foreach (['2026-06-26', '1999-01-01'] as $old) {
            $this->assertMaxQueries(1, fn () => $this->acting($c)->postJson('/api/my/requests', $this->form(['dr_date' => $old]))->assertStatus(422)
                ->assertJsonPath('message', 'This delivery is over 180 days old. Ask your account specialist.'));
        }
        $this->assertSame(0, VoucherRequest::count());
        $this->acting($c)->postJson('/api/my/requests', $this->form(['dr_date' => '2026-06-27']))->assertCreated(); // the 180th day

        $old = $this->req($c, ['dr_date' => '2026-06-01']); // filed in time, returned late: it can still be fixed
        $this->acting($c)->postJson("/api/my/requests/{$old->id}/fix", $this->form(['dr_no' => 'MADBDR0000037692', 'dr_date' => '2026-06-01']))->assertOk();
    }

    public function test_the_specialist_must_be_an_active_person_who_can_endorse(): void
    {
        $c = $this->customer();
        $logistics = $this->staff('logistics');
        $gone = User::factory()->create(['is_active' => false, 'role_id' => $this->as->role_id]);

        foreach ([$logistics->id, $gone->id, 999999] as $id) {
            $this->acting($c)->postJson('/api/my/requests', $this->form(['account_specialist_id' => $id]))
                ->assertStatus(422)->assertJsonPath('message', 'Choose your account specialist from the list.');
        }
        $this->assertSame(0, VoucherRequest::count());
        $this->assertSame(0, DB::table('request_events')->count());
    }

    public function test_a_dr_already_filed_is_refused_without_naming_the_ticket(): void
    {
        $this->req($this->customer('else@example.com'), ['ticket_no' => 'RTV-9-37690', 'customer_dr' => 'MAD037690', 'stage' => 'filed']);
        $c = $this->customer();

        $r = $this->assertMaxQueries(3, fn () => $this->acting($c)->postJson('/api/my/requests', $this->form())->assertStatus(422));

        $r->assertJsonPath('message', 'This delivery was already filed. See your Requests, or ask your account specialist.');
        $this->assertStringNotContainsString('RTV-', $r->getContent());
    }

    /** An old-sheet request holding a voucher, as about 1,700 imported ones are: a digit-only DR with its own code. */
    private function vouchered(string $dr, string $code): VoucherRequest
    {
        $old = $this->req($this->customer('old'.$this->n.'@example.com'), ['source' => 'import', 'customer_dr' => null, 'stage' => 'issued', 'dr_no' => $dr]);
        Voucher::create(['request_id' => $old->id, 'customer_id' => $old->customer_id, 'dr_no' => $dr, 'code' => $code, 'amount' => '5.00', 'status' => 'active']);

        return $old;
    }

    public function test_a_delivery_that_already_has_a_voucher_is_refused_without_naming_the_ticket(): void
    {
        $this->vouchered('037690', 'MAD037690'); // the sheet's DR differs; the delivery's code is the same
        $c = $this->customer();

        $r = $this->assertMaxQueries(3, fn () => $this->acting($c)->postJson('/api/my/requests', $this->form())->assertStatus(422));

        $r->assertJsonPath('message', 'This delivery already has a voucher. See your Vouchers, or ask your account specialist.');
        $this->assertStringNotContainsString('RTV-', $r->getContent());
        $this->assertSame(0, VoucherRequest::where('source', 'customer')->count());
    }

    public function test_another_spelling_of_a_filed_delivery_is_already_filed(): void
    {
        $first = $this->customer();
        $this->order($first);
        $this->acting($first)->postJson('/api/my/requests', $this->form())->assertCreated();
        $c = $this->customer('else@example.com');

        foreach (['MADBDR37690', 'maddr 0037690'] as $dr) {
            $this->assertMaxQueries(3, fn () => $this->acting($c)->postJson('/api/my/requests', $this->form(['dr_no' => $dr, 'order_reference' => 'CRS45501']))
                ->assertStatus(422)->assertJsonPath('message', 'This delivery was already filed. See your Requests, or ask your account specialist.'));
        }
        $this->assertSame(1, VoucherRequest::count());
    }

    /** QA-07: somebody else's DR is accepted but holds nothing, so the owner still files it, with the same order and DR on the form. */
    public function test_filing_another_customers_dr_does_not_lock_the_owner_out(): void
    {
        $owner = $this->customer('owner@example.com');
        $this->order($owner);
        $squatter = $this->customer('squatter@example.com');

        $a = $this->acting($squatter)->postJson('/api/my/requests', $this->form())->assertCreated()->json('request.id');
        $r = $this->assertMaxQueries(3, fn () => $this->acting($owner)->postJson('/api/my/requests', $this->form())->assertCreated());

        $r->assertJsonPath('request.ticket_no', "RTV-45500-37690-{$owner->id}"); // the plain number is on the other claim
        $mine = VoucherRequest::findOrFail($r->json('request.id'));
        $this->assertSame([null, 'MAD037690'], [VoucherRequest::find($a)->customer_dr, $mine->customer_dr]);
        $this->assertSame("RTV-45500-37690-{$owner->id}", $mine->ticket_no);
        $this->assertDatabaseHas('request_events', ['request_id' => $mine->id, 'action' => 'filed', 'actor_type' => 'customer', 'actor_id' => $owner->id]);

        // held now: a third customer is told so, and so is the squatter who asks again
        $third = $this->customer('third@example.com');
        foreach ([$third, $squatter] as $c) {
            $this->acting($c)->postJson('/api/my/requests', $this->form())->assertStatus(422)
                ->assertJsonPath('message', 'This delivery was already filed. See your Requests, or ask your account specialist.');
        }
        $this->assertSame(2, VoucherRequest::count());
    }

    public function test_an_unproven_claim_is_still_one_per_customer_however_the_dr_is_spelled(): void
    {
        $c = $this->customer();
        $id = $this->acting($c)->postJson('/api/my/requests', $this->form())->assertCreated()->json('request.id');

        foreach (['MADBDR0000037690', 'MADBDR37690'] as $dr) {
            $this->acting($c)->postJson('/api/my/requests', $this->form(['dr_no' => $dr, 'order_reference' => 'CRS2']))->assertStatus(422);
        }
        DB::table('voucher_requests')->where('id', $id)->update(['stage' => 'rejected']); // a reject does not let them file it again
        $this->acting($c)->postJson('/api/my/requests', $this->form(['order_reference' => 'CRS2']))->assertStatus(422);
        $this->assertSame(1, VoucherRequest::count());
    }

    public function test_an_old_sheet_request_with_the_same_ticket_still_stops_a_new_one(): void
    {
        $this->req($this->customer('old@example.com'), ['source' => 'import', 'customer_dr' => null, 'stage' => 'filed', 'ticket_no' => 'RTV-45500-37690', 'dr_no' => '37690']);

        $this->acting($this->customer())->postJson('/api/my/requests', $this->form())->assertStatus(422);
        $this->assertSame(1, VoucherRequest::count());
    }

    /** Each of these was another delivery to the unique index, while MySQL reads the accented one as the real DR. */
    public function test_a_dr_is_letters_and_digits_only(): void
    {
        $c = $this->customer();

        foreach (['MADBDR-0000037690', "M\u{00C0}DBDR0000037690", "MADBDR\u{200B}0000037690", 'MADBDR/37690'] as $dr) {
            $this->assertMaxQueries(1, fn () => $this->acting($c)->postJson('/api/my/requests', $this->form(['dr_no' => $dr])))
                ->assertStatus(422)->assertJsonPath('errors.dr_no.0', 'A DR number is letters and digits only, like MADBDR0000037690.');
        }
        $this->assertSame(0, VoucherRequest::count());
    }

    public function test_a_fix_holds_the_delivery_only_when_the_dr_is_on_their_order_and_never_takes_a_held_one(): void
    {
        $c = $this->customer();
        $this->order($c);
        $r = $this->req($c, ['customer_dr' => null, 'dr_key' => 'MAD000009']);

        $this->assertMaxQueries(3, fn () => $this->acting($c)->postJson("/api/my/requests/{$r->id}/fix", $this->form())->assertOk());
        $this->assertSame(['MAD037690', 'MAD037690'], [$r->refresh()->customer_dr, $r->dr_key]);

        $other = $this->customer('else@example.com');
        $o = $this->req($other, ['customer_dr' => 'MAD000010', 'dr_key' => 'MAD000010']);
        $this->assertMaxQueries(3, fn () => $this->acting($other)->postJson("/api/my/requests/{$o->id}/fix", $this->form())
            ->assertStatus(422)->assertJsonPath('message', 'This delivery was already filed. See your Requests, or ask your account specialist.'));
        $this->assertSame('returned', $o->refresh()->stage);

        $this->acting($other)->postJson("/api/my/requests/{$o->id}/fix", $this->form(['dr_no' => 'MADBDR0000055555']))->assertOk(); // on nobody's order
        $this->assertSame([null, 'MAD055555'], [$o->refresh()->customer_dr, $o->dr_key]);
    }

    public function test_a_fix_onto_a_delivery_with_a_voucher_is_refused_and_stays_returned(): void
    {
        $this->vouchered('MADBDR0000037690', 'MAD037690');
        $c = $this->customer();
        $r = $this->req($c);

        $this->assertMaxQueries(3, fn () => $this->acting($c)->postJson("/api/my/requests/{$r->id}/fix", $this->form())
            ->assertStatus(422)->assertJsonPath('message', 'This delivery already has a voucher. See your Vouchers, or ask your account specialist.'));
        $this->assertSame(['returned', $r->dr_no], [$r->fresh()->stage, $r->fresh()->dr_no]);
    }

    public function test_photos_go_only_to_their_own_open_request(): void
    {
        $c = $this->customer();
        $mine = $this->req($c, ['stage' => 'filed']);
        $theirs = $this->req($this->customer('else@example.com'), ['stage' => 'filed']);
        $done = $this->req($c, ['stage' => 'endorsed']);
        $file = fn () => UploadedFile::fake()->createWithContent('dr.jpg', self::JPEG);

        $this->assertMaxQueries(2, fn () => $this->acting($c)->post("/api/my/requests/{$mine->id}/photos", ['file' => $file()], ['Accept' => 'application/json'])->assertCreated());
        $this->acting($c)->post("/api/my/requests/{$theirs->id}/photos", ['file' => $file()], ['Accept' => 'application/json'])->assertStatus(409);
        $this->acting($c)->post("/api/my/requests/{$done->id}/photos", ['file' => $file()], ['Accept' => 'application/json'])->assertStatus(409);

        $this->assertDatabaseHas('request_photos', ['request_id' => $mine->id, 'source' => 'upload', 'uploaded_by' => null]);
        $this->assertSame(1, DB::table('request_photos')->count());
        $this->assertCount(1, Storage::disk('local')->allFiles()); // the refused files were removed again
    }

    public function test_a_returned_request_is_fixed_and_sent_again_with_the_same_ticket(): void
    {
        $c = $this->customer();
        $r = $this->req($c, ['ticket_no' => 'RTV-1-77', 'endorsed_by' => $this->as->id, 'endorsed_at' => now()]);

        $this->assertMaxQueries(3, fn () => $this->acting($c)->postJson("/api/my/requests/{$r->id}/fix", $this->form(['pcs_claimed' => 7]))->assertOk()->assertJsonPath('request.stage', 'filed'));

        $r->refresh();
        $this->assertSame(['filed', null, null, 7, 'RTV-1-77', 'pending'], [$r->stage, $r->remarks, $r->endorsed_by, $r->pcs_claimed, $r->ticket_no, $r->erp_status]);
        $this->assertDatabaseHas('request_events', ['request_id' => $r->id, 'action' => 'fixed', 'actor_type' => 'customer', 'actor_id' => $c->id, 'from_stage' => 'returned']);
    }

    public function test_only_their_own_returned_request_can_be_fixed(): void
    {
        $c = $this->customer();
        $theirs = $this->req($this->customer('else@example.com'));
        $filed = $this->req($c, ['stage' => 'filed']);
        $imported = $this->req($c, ['source' => 'import', 'customer_dr' => null]);

        $this->acting($c)->postJson("/api/my/requests/{$theirs->id}/fix", $this->form())->assertNotFound();
        $this->acting($c)->postJson("/api/my/requests/{$imported->id}/fix", $this->form())->assertNotFound();
        $this->assertMaxQueries(3, fn () => $this->acting($c)->postJson("/api/my/requests/{$filed->id}/fix", $this->form())->assertStatus(409));
        $this->assertSame('returned', $theirs->fresh()->stage);
        $this->assertSame('returned', $imported->fresh()->stage);
    }

    public function test_a_customer_never_rewrites_an_ra_request(): void
    {
        $c = $this->customer();
        $ra = $this->req($c, ['source' => 'ra', 'customer_dr' => null]); // returned before the rule (QA-06)

        $this->assertMaxQueries(3, fn () => $this->acting($c)->postJson("/api/my/requests/{$ra->id}/fix", $this->form(['pcs_claimed' => 60]))->assertNotFound());
        $this->assertSame(['returned', 5, null], [$ra->fresh()->stage, $ra->fresh()->pcs_claimed, $ra->fresh()->customer_dr]);
        $this->acting($c)->getJson("/api/my/requests/{$ra->id}")->assertOk()->assertJsonPath('request.actions', []);
    }

    public function test_a_fix_with_a_specialist_who_cannot_endorse_is_refused(): void
    {
        $c = $this->customer();
        $r = $this->req($c);

        $this->acting($c)->postJson("/api/my/requests/{$r->id}/fix", $this->form(['account_specialist_id' => $this->staff('logistics')->id]))
            ->assertStatus(422)->assertJsonPath('message', 'Choose your account specialist from the list.');
        $this->assertSame('returned', $r->fresh()->stage);
    }

    public function test_the_request_screen_offers_the_fix_with_what_the_form_needs(): void
    {
        $c = $this->customer();
        $r = $this->req($c);

        $this->acting($c)->getJson("/api/my/requests/{$r->id}")->assertOk()
            ->assertJsonPath('request.actions', ['fix'])
            ->assertJsonPath('request.issue_id', $r->issue_type_id)
            ->assertJsonPath('request.specialist_id', $this->as->id)
            ->assertJsonPath('request.remarks', 'Add a photo of the DR.');
        $this->assertMaxQueries(1, fn () => $this->acting($c)->get("/my-requests/{$r->id}/fix")->assertOk()->assertSee('filing(', false)->assertDontSee('Add a photo of the DR.'));

        $this->revoke('requests.edit');
        $this->acting($c)->getJson("/api/my/requests/{$r->id}")->assertJsonPath('request.actions', []);
        $this->acting($c)->get("/my-requests/{$r->id}/fix")->assertForbidden();
        $this->acting($c)->postJson("/api/my/requests/{$r->id}/fix", $this->form())->assertForbidden();
    }

    public function test_without_the_add_permission_there_is_no_filing(): void
    {
        $c = $this->customer();
        $this->acting($c)->getJson('/api/me')->assertJsonPath('file', '/file');

        $this->revoke('requests.add');

        $this->acting($c)->getJson('/api/me')->assertJsonPath('file', null);
        $this->acting($c)->get('/file')->assertForbidden();
        $this->acting($c)->postJson('/api/my/requests', $this->form())->assertForbidden();
        $this->acting($c)->getJson('/api/my/file/options')->assertOk(); // still open for Fix and resend (requests.edit)
    }

    public function test_staff_and_guests_cannot_reach_the_customer_routes_and_customers_not_the_staff_ones(): void
    {
        $admin = $this->staff('admin');
        $c = $this->customer();

        $this->actingAs($admin)->getJson('/api/my/file/options')->assertUnauthorized();
        $this->actingAs($admin)->postJson('/api/my/requests', $this->form())->assertUnauthorized();
        app('auth')->forgetGuards();
        $this->postJson('/api/my/requests', $this->form())->assertUnauthorized();
        $this->acting($c)->postJson('/api/requests', [...$this->form(), 'customer_id' => $c->id])->assertUnauthorized();
        $this->acting($c)->getJson('/api/requests/options')->assertUnauthorized();
        $this->assertSame(0, VoucherRequest::count());
    }

    public function test_a_cold_cache_stays_in_budget_once_warmed(): void
    {
        $c = $this->customer();
        Cache::flush();
        CacheWarmer::run();

        $this->assertMaxQueries(2, fn () => $this->acting($c)->getJson('/api/my/file/options')->assertOk());
        $this->assertMaxQueries(3, fn () => $this->acting($c)->postJson('/api/my/requests', $this->form())->assertCreated());
    }
}
