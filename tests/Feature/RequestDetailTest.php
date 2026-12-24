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

/** The two JSON endpoints behind the request screen: GET /api/requests/{id} and /history. */
class RequestDetailTest extends TestCase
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
    }

    private function signIn(User $user): static
    {
        Role::cached($user->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function staff(string $role, string $name = 'Staff'): User
    {
        return User::factory()->create(['name' => $name, 'role_id' => Role::where('code', $role)->value('id')]);
    }

    private function request(?User $specialist = null, array $over = []): VoucherRequest
    {
        $this->n++;
        $c = Customer::firstOrCreate(['email' => 'maria@example.com'], ['name' => 'Maria Santos']);
        $r = VoucherRequest::create([
            'ticket_no' => "RTV-{$this->n}-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "DR{$this->n}", 'customer_dr' => "DR{$this->n}",
            'shopify_order_name' => 'CRS45500', 'dr_date' => '2026-12-18', 'issue_type_id' => IssueType::where('code', 'wrong_sku_delivered')->value('id'),
            'pcs_claimed' => 71, 'source' => 'customer', 'stage' => 'filed', 'account_specialist_id' => $specialist?->id, 'notes' => 'Trays came cracked',
            ...$over,
        ]);
        RequestEvent::record($r->id, 'filed', 'staff', $specialist?->id, null, 'filed');

        return $r;
    }

    public function test_the_detail_has_the_request_the_bos_check_and_the_returned_lines(): void
    {
        $paolo = $this->staff('account_specialist', 'Paolo Reyes');
        $r = $this->request($paolo);
        DB::table('voucher_requests')->where('id', $r->id)->update([
            'erp_status' => 'ok', 'auto_validated' => true, 'pcs_erp' => 71, 'amount_computed' => '615.33', 'erp_checked_at' => now(),
            'bos_received_date' => '2026-12-18', 'bos_cust_no' => 'CUST1',
        ]);
        RequestLine::create(['request_id' => $r->id, 'item_code' => '14000084', 'item_desc' => 'BROWN LARGE PCS', 'pcs' => 71, 'price_per_pc' => '8.6667', 'amount' => '615.33']);
        RequestLine::create(['request_id' => $r->id, 'item_code' => '99999999', 'item_desc' => null, 'pcs' => 0, 'price_per_pc' => '0', 'amount' => '0']);

        $admin = $this->signIn($this->staff('admin'));
        $res = $this->assertMaxQueries(3, fn () => $admin->getJson("/api/requests/{$r->id}"));

        $res->assertOk()
            ->assertJsonPath('request.ticket', $r->ticket_no)
            ->assertJsonPath('request.stage', 'filed')
            ->assertJsonPath('request.status', 'To verify')
            ->assertJsonPath('request.customer', 'Maria Santos')
            ->assertJsonPath('request.email', 'maria@example.com')
            ->assertJsonPath('request.specialist', 'Paolo Reyes')
            ->assertJsonPath('request.dr', 'DR1')
            ->assertJsonPath('request.order', 'CRS45500')
            ->assertJsonPath('request.delivered', '2026-12-18')
            ->assertJsonPath('request.issue', 'Wrong SKU delivered')
            ->assertJsonPath('request.issue_code', 'wrong_sku_delivered')
            ->assertJsonPath('request.pcs', 71)
            ->assertJsonPath('request.notes', 'Trays came cracked')
            ->assertJsonPath('request.check.status', 'ok')
            ->assertJsonPath('request.check.auto_validated', true)
            ->assertJsonPath('request.check.pcs_bos', 71)
            ->assertJsonPath('request.check.amount', '615.33')
            ->assertJsonPath('request.check.delivered', '2026-12-18')
            ->assertJsonPath('request.check.code', 'CUST1')
            ->assertJsonPath('request.check.lines.0', ['item' => 'BROWN LARGE PCS', 'code' => '14000084', 'pcs' => 71, 'amount' => '615.33'])
            ->assertJsonPath('request.check.lines.1.item', '99999999'); // no item name: the code stands in
    }

    public function test_every_bos_result_comes_back_as_it_is_stored(): void
    {
        $admin = $this->signIn($this->staff('admin'));

        foreach (['pending' => null, 'ok' => 71, 'no_match' => 60, 'no_data' => null, 'price_check' => 71] as $status => $bosPcs) {
            $r = $this->request();
            DB::table('voucher_requests')->where('id', $r->id)->update(['erp_status' => $status, 'pcs_erp' => $bosPcs]);

            $admin->getJson("/api/requests/{$r->id}")->assertOk()
                ->assertJsonPath('request.check.status', $status)
                ->assertJsonPath('request.check.pcs_bos', $bosPcs)
                ->assertJsonPath('request.check.lines', []);
        }
    }

    /** QA-07: the account specialist sees whose order the DR is on. */
    public function test_the_check_says_whose_order_the_dr_is_on(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->request($as, ['customer_dr' => null]);
        DB::table('customers')->where('id', $r->customer_id)->update(['shopify_customer_id' => '111']);
        $order = fn (string $name, string $shopifyId) => DB::table('orders')->insert(['shopify_order_id' => $name, 'name' => $name, 'shopify_customer_id' => $shopifyId, 'placed_at' => now(),
            'financial_status' => 'PAID', 'subtotal' => '1.00', 'discounts' => '0.00', 'total' => '1.00', 'items' => '[]', 'shopify_updated_at' => now(), 'synced_at' => now()]);
        $order('CRS1', '222');
        $order('CRS2', '111');
        Role::cached($as->role_id); // warm, like a real request
        $owner = fn () => $this->assertMaxQueries(3, fn () => $this->signIn($as)->getJson("/api/requests/{$r->id}")->assertOk())->json('request.check');

        $this->assertSame(['unknown', false], [$owner()['owner'], $owner()['holds']]);

        DB::table('order_drs')->insert(['shopify_order_name' => 'CRS1', 'dr_no' => $r->dr_no, 'delivered_value' => '1.00', 'fetched_at' => now()]);
        $this->assertSame('other', $owner()['owner']);

        DB::table('order_drs')->update(['shopify_order_name' => 'CRS2']);
        $r->forceFill(['customer_dr' => 'X1'])->save();
        $this->assertSame(['own', true], [$owner()['owner'], $owner()['holds']]);
    }

    public function test_the_detail_respects_who_may_see_it_and_never_says_whether_it_exists(): void
    {
        $paolo = $this->staff('account_specialist', 'Paolo');
        $lia = $this->staff('account_specialist', 'Lia');
        $mine = $this->request($paolo);
        $hers = $this->request($lia);
        $unassigned = $this->request();
        $gone = $this->request($paolo);
        $gone->delete();

        $this->signIn($paolo)->getJson("/api/requests/{$mine->id}")->assertOk();
        $this->signIn($paolo)->getJson("/api/requests/{$hers->id}")->assertNotFound();
        $this->signIn($paolo)->getJson("/api/requests/{$unassigned->id}")->assertNotFound();
        $this->signIn($paolo)->getJson("/api/requests/{$gone->id}")->assertNotFound();
        $this->signIn($paolo)->getJson('/api/requests/999999')->assertNotFound(); // same answer as a hidden one

        foreach (['admin', 'logistics'] as $role) {
            $user = $this->staff($role);
            $this->signIn($user)->getJson("/api/requests/{$hers->id}")->assertOk();
            $this->signIn($user)->getJson("/api/requests/{$unassigned->id}")->assertOk();
            $this->signIn($user)->getJson("/api/requests/{$gone->id}")->assertNotFound();
        }
    }

    public function test_a_hidden_request_costs_two_queries(): void
    {
        $r = $this->request($this->staff('account_specialist', 'Lia'));
        $paolo = $this->signIn($this->staff('account_specialist', 'Paolo'));

        $this->assertMaxQueries(2, fn () => $paolo->getJson("/api/requests/{$r->id}")->assertNotFound());
        $this->assertMaxQueries(2, fn () => $paolo->getJson("/api/requests/{$r->id}/history")->assertNotFound());
    }

    public function test_a_role_without_the_permission_and_a_guest_are_turned_away(): void
    {
        $r = $this->request();
        $role = Role::create(['code' => 'viewer', 'name' => 'Viewer', 'is_system' => false]);
        $viewer = User::factory()->create(['role_id' => $role->id]);

        $this->getJson("/api/requests/{$r->id}")->assertUnauthorized(); // before signing in: the session sticks to the test
        $this->getJson("/api/requests/{$r->id}/history")->assertUnauthorized();
        $this->signIn($viewer)->getJson("/api/requests/{$r->id}")->assertForbidden();
        $this->signIn($viewer)->getJson("/api/requests/{$r->id}/history")->assertForbidden();
    }

    public function test_the_history_lists_the_events_oldest_first_with_who_did_them(): void
    {
        $paolo = $this->staff('account_specialist', 'Paolo Reyes');
        $r = $this->request($paolo);
        RequestEvent::record($r->id, 'erp_checked', 'system', null, null, null, 'BOS shows 71 pcs returned, the same as the claim. Auto-validated.', ['bos_customer_codes' => ['CUST1']]);
        RequestEvent::record($r->id, 'fixed', 'customer', null);

        $admin = $this->signIn($this->staff('admin'));
        $res = $this->assertMaxQueries(3, fn () => $admin->getJson("/api/requests/{$r->id}/history"));

        $res->assertOk()->assertJsonCount(3, 'events');
        $this->assertSame(['filed', 'erp_checked', 'fixed'], $res->json('events.*.action'));
        $this->assertSame(['Paolo Reyes', 'System', 'Customer'], $res->json('events.*.who'));
        $this->assertSame('BOS shows 71 pcs returned, the same as the claim. Auto-validated.', $res->json('events.1.note'));
        $this->assertSame(['filed', null], [$res->json('events.0.to'), $res->json('events.0.from')]);
        $this->assertStringNotContainsString('CUST1', $res->getContent(), 'raw event meta is not sent');
    }

    public function test_the_position_follows_the_list_newest_first(): void
    {
        $ids = [];
        for ($i = 0; $i < 4; $i++) {
            $ids[] = $this->request()->id;
        }
        [$oldest, $b, $c, $newest] = $ids;
        $admin = $this->signIn($this->staff('admin'));

        $nav = fn (int $id) => $admin->getJson("/api/requests/{$id}/history")->assertOk()->json('nav');

        $this->assertSame(['newer' => null, 'older' => $c, 'pos' => 1, 'total' => 4], $nav($newest));
        $this->assertSame(['newer' => $c, 'older' => $oldest, 'pos' => 3, 'total' => 4], $nav($b));
        $this->assertSame(['newer' => $b, 'older' => null, 'pos' => 4, 'total' => 4], $nav($oldest));
    }

    public function test_the_position_stays_inside_what_the_specialist_may_see_and_skips_deleted(): void
    {
        $paolo = $this->staff('account_specialist', 'Paolo');
        $lia = $this->staff('account_specialist', 'Lia');
        $a = $this->request($paolo)->id;
        $this->request($lia);
        $gone = $this->request($paolo);
        $gone->delete();
        $b = $this->request($paolo)->id;
        $this->request(null);

        $nav = fn (int $id) => $this->signIn($paolo)->getJson("/api/requests/{$id}/history")->assertOk()->json('nav');

        $this->assertSame(['newer' => null, 'older' => $a, 'pos' => 1, 'total' => 2], $nav($b));
        $this->assertSame(['newer' => $b, 'older' => null, 'pos' => 2, 'total' => 2], $nav($a));
    }

    public function test_the_existing_options_route_is_not_swallowed_by_the_id_route(): void
    {
        $this->signIn($this->staff('admin'))->getJson('/api/requests/options')->assertOk()->assertJsonStructure(['issue_types']);
    }
}
