<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\CacheWarmer;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The filing form's "Which delivery?" (slice 34d): GET /api/my/orders/{name}/drs, the DRs of the customer's own order. */
class MyOrderDrsTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class]);
        Cache::flush();
        CacheWarmer::run();
    }

    private function customer(?string $shopifyId = '9929405431999', string $email = 'maria@example.com'): Customer
    {
        $c = new Customer;
        $c->forceFill(['email' => $email, 'name' => 'MARIA SANTOS', 'shopify_customer_id' => $shopifyId, 'is_active' => true, 'password' => 'secret-pass-1'])->save();

        return $c;
    }

    private function acting(Customer $c): static
    {
        app('auth')->forgetGuards();

        return $this->withSession(['login_customer_'.sha1(SessionGuard::class) => $c->id]);
    }

    /** An order of $shopifyId with its DRs: [dr => received date or null]. */
    private function order(string $name, array $drs, string $shopifyId = '9929405431999'): void
    {
        DB::table('orders')->insert([
            'shopify_order_id' => (string) (8000 + ++$this->n), 'name' => $name, 'shopify_customer_id' => $shopifyId,
            'placed_at' => '2026-12-10 10:00:00', 'financial_status' => 'PAID', 'fulfillment_status' => 'FULFILLED', 'fulfilled_at' => '2026-12-11 10:00:00',
            'subtotal' => '1000.00', 'discounts' => '0.00', 'total' => '1000.00', 'items' => '[]', 'shopify_updated_at' => now(), 'synced_at' => now(),
        ]);
        foreach ($drs as $dr => $on) {
            DB::table('order_drs')->insert(['shopify_order_name' => $name, 'dr_no' => $dr, 'received_on' => $on, 'delivered_value' => '500.00', 'fetched_at' => now()]);
        }
    }

    private function drs(Customer $c, string $name, int $max = 2): array
    {
        return $this->assertMaxQueries($max, fn () => $this->acting($c)->getJson("/api/my/orders/{$name}/drs")->assertOk())->json('drs');
    }

    public function test_their_order_lists_its_drs_dated_first_oldest_first_for_two_queries(): void
    {
        $c = $this->customer();
        $this->order('CRS45507', ['MADBDR0000037799' => null, 'MADBDR0000037750' => '2026-12-20', 'MADBDR0000037714' => '2026-12-18']);

        $this->assertSame([
            ['dr' => 'MADBDR0000037714', 'received' => '2026-12-18', 'filed' => false],
            ['dr' => 'MADBDR0000037750', 'received' => '2026-12-20', 'filed' => false],
            ['dr' => 'MADBDR0000037799', 'received' => null, 'filed' => false],
        ], $this->drs($c, 'CRS45507'));
    }

    public function test_a_lower_case_or_hash_order_number_finds_the_same_order(): void
    {
        $c = $this->customer();
        $this->order('CRS45507', ['MADBDR0000037714' => '2026-12-18']);

        $this->assertCount(1, $this->drs($c, 'crs45507'));
        $this->assertCount(1, $this->drs($c, '%23CRS45507'));
    }

    public function test_another_customers_order_or_an_unknown_one_is_an_empty_list_not_a_404(): void
    {
        $c = $this->customer();
        $this->order('CRS1', ['MADBDR0000000001' => '2026-12-18'], '5550000000001');

        $this->assertSame([], $this->drs($c, 'CRS1'));
        $this->assertSame([], $this->drs($c, 'CRS999'));
    }

    public function test_a_dr_that_already_has_a_voucher_is_flagged_filed(): void
    {
        $c = $this->customer();
        $this->order('CRS45507', ['MADBDR0000037714' => '2026-12-18', 'MADBDR0000037750' => '2026-12-20']);
        $id = DB::table('voucher_requests')->insertGetId(['ticket_no' => 'RTV-30001-37714', 'customer_id' => $c->id, 'dr_no' => 'MADBDR0000037714',
            'shopify_order_name' => 'CRS30001', 'dr_date' => '2026-01-05', 'issue_type_id' => 1, 'pcs_claimed' => 3, 'source' => 'import', 'stage' => 'issued',
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('vouchers')->insert(['request_id' => $id, 'customer_id' => $c->id, 'dr_no' => 'MADBDR0000037714', 'code' => 'MAD037714', 'amount' => '5.00',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame([true, false], array_column($this->drs($c, 'CRS45507'), 'filed'));
    }

    public function test_a_filed_dr_is_flagged_without_its_ticket_deleted_ones_too(): void
    {
        $c = $this->customer();
        $other = $this->customer('5550000000001', 'other@example.com');
        $this->order('CRS45507', ['MADBDR0000037714' => '2026-12-18', 'MADBDR0000037750' => '2026-12-20', 'MADBDR0000037799' => '2026-12-21']);
        foreach (['MADBDR0000037714' => null, 'MADBDR0000037750' => now()] as $dr => $deleted) {
            DB::table('voucher_requests')->insert(['ticket_no' => 'RTV-45507-'.substr($dr, -5), 'customer_id' => $other->id, 'dr_no' => $dr, 'customer_dr' => $dr,
                'shopify_order_name' => 'CRS45507', 'dr_date' => '2026-12-18', 'issue_type_id' => 1, 'pcs_claimed' => 3, 'source' => 'customer', 'stage' => 'filed',
                'deleted_at' => $deleted, 'created_at' => now(), 'updated_at' => now()]);
        }

        $r = $this->acting($c)->getJson('/api/my/orders/CRS45507/drs')->assertOk();

        $this->assertSame([true, true, false], array_column($r->json('drs'), 'filed'));
        $this->assertStringNotContainsString('RTV-', $r->getContent());
    }

    /** QA-07: another customer's claim that holds nothing does not mark it; the customer's own does, held or not. */
    public function test_an_unproven_claim_marks_a_dr_filed_only_for_its_own_customer(): void
    {
        $c = $this->customer();
        $other = $this->customer('5550000000001', 'other@example.com');
        $this->order('CRS45507', ['MADBDR0000037714' => '2026-12-18', 'MADBDR0000037750' => '2026-12-20']);
        foreach (['MADBDR0000037714' => $other, 'MADBDR0000037750' => $c] as $dr => $who) {
            DB::table('voucher_requests')->insert(['ticket_no' => 'RTV-45507-'.substr($dr, -5), 'customer_id' => $who->id, 'dr_no' => $dr, 'dr_key' => 'MAD0'.substr($dr, -5),
                'shopify_order_name' => 'CRS45507', 'dr_date' => '2026-12-18', 'issue_type_id' => 1, 'pcs_claimed' => 3, 'source' => 'customer', 'stage' => 'filed',
                'created_at' => now(), 'updated_at' => now()]);
        }

        $this->assertSame([false, true], array_column($this->drs($c, 'CRS45507'), 'filed'));
    }

    public function test_a_customer_with_no_shopify_id_gets_an_empty_list_for_one_query(): void
    {
        $this->assertSame([], $this->drs($this->customer(null), 'CRS45507', 1));
    }

    public function test_staff_cannot_ask_and_a_customer_without_the_form_permission_is_refused(): void
    {
        $staff = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
        $this->actingAs($staff)->getJson('/api/my/orders/CRS45507/drs')->assertUnauthorized();

        $customerRole = Role::where('code', 'customer')->first();
        $customerRole->permissions()->detach(Permission::whereIn('code', ['requests.form', 'requests.add', 'requests.edit'])->pluck('id'));
        Role::forgetCache();
        CacheWarmer::run();
        $this->acting($this->customer())->getJson('/api/my/orders/CRS45507/drs')->assertForbidden();
    }
}
