<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\IssueType;
use App\Models\Role;
use App\Models\User;
use App\Models\VoucherRequest;
use App\Support\CacheWarmer;
use App\Support\SettingRules;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The customer's Orders (slice 34b, docs/rules.md, Orders): their own orders only, from the local copy, and Report a problem. */
class MyOrdersTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class]);
        Cache::flush();
        CacheWarmer::run();
        $this->travelTo('2026-12-23 12:00:00');
    }

    private function customer(?string $shopifyId = '9929405431999', string $email = 'maria@example.com'): Customer
    {
        $c = new Customer;
        $c->forceFill(['email' => $email, 'name' => 'MARIA SANTOS', 'shopify_customer_id' => $shopifyId, 'is_active' => true, 'password' => 'secret-pass-1'])->save();

        return $c;
    }

    /** Signed in the way a real browser is: an id in the session, so auth costs its real query. */
    private function acting(Customer $c): static
    {
        app('auth')->forgetGuards();

        return $this->withSession(['login_customer_'.sha1(SessionGuard::class) => $c->id]);
    }

    private function order(string $name, array $over = []): void
    {
        DB::table('orders')->insert([
            'shopify_order_id' => (string) (6000 + ++$this->n), 'name' => $name, 'shopify_customer_id' => '9929405431999',
            'placed_at' => '2026-12-20 20:'.(59 - $this->n).':29', 'financial_status' => 'PAID', 'fulfillment_status' => 'FULFILLED', 'fulfilled_at' => '2026-12-21 13:10:53',
            'cancelled_at' => null, 'subtotal' => '18664.00', 'discounts' => '0.00', 'total' => '18664.00',
            'items' => json_encode([['title' => 'Premium Eggs - Large 12s (Luzon)', 'sku' => 'LBF', 'qty' => 100, 'price' => '130.64'], ['title' => 'Ordinary Brown Eggs - Medium (M) 30s (Luzon)', 'sku' => 'MBA', 'qty' => 20, 'price' => '280.00']]),
            'shopify_updated_at' => '2026-12-21 13:10:53', 'synced_at' => now(), ...$over,
        ]);
    }

    private function orders(Customer $c, int $max = 2): array
    {
        return $this->assertMaxQueries($max, fn () => $this->acting($c)->getJson('/api/my/orders')->assertOk())->json('orders');
    }

    private function setting(string $key, mixed $value): void
    {
        DB::table('settings')->upsert([['key' => $key, 'value' => json_encode($value), 'updated_at' => now()]], ['key'], ['value']);
        SettingRules::put($key, $value);
    }

    public function test_the_shell_is_one_query_and_the_list_two(): void
    {
        $c = $this->customer();
        $this->order('CRS45524');

        $this->assertMaxQueries(1, fn () => $this->acting($c)->get('/my-orders')->assertOk()->assertSee('x-data="myOrders"', false));
        $o = $this->orders($c)[0];

        $this->assertSame(['CRS45524', true, 2, 'way', '18664.00', '18664.00', '0.00', []], [$o['name'], $o['paid'], $o['at'], $o['state'], $o['subtotal'], $o['total'], $o['discounts'], $o['codes']]);
        $this->assertSame(['13064.00', '5600.00'], array_column($o['items'], 'amount')); // 100 x 130.64, 20 x 280.00, never a float
        $this->assertSame('2026-12-21T13:10:53+08:00', $o['fulfilled_at']);
    }

    public function test_only_their_own_orders_newest_first_and_no_cancelled_ones(): void
    {
        $c = $this->customer();
        $this->order('CRS1', ['placed_at' => '2026-12-01 10:00:00']);
        $this->order('CRS2', ['placed_at' => '2026-12-22 10:00:00', 'financial_status' => 'PENDING', 'fulfillment_status' => 'UNFULFILLED', 'fulfilled_at' => null]);
        $this->order('CRS3', ['cancelled_at' => '2026-12-22 11:00:00']);
        $this->order('CRS4', ['shopify_customer_id' => '111']); // someone else's
        $this->order('CRS5', ['shopify_customer_id' => null]); // a guest order

        $list = $this->orders($c);

        $this->assertSame(['CRS2', 'CRS1'], array_column($list, 'name'));
        $this->assertSame([false, 1, 'packing', false], [$list[0]['paid'], $list[0]['at'], $list[0]['state'], $list[0]['can_report']]);
    }

    public function test_search_finds_an_order_number_an_item_or_a_voucher_code_among_their_own_orders_only(): void
    {
        $c = $this->customer();
        $this->order('CRS45500', ['items' => json_encode([['title' => 'Ordinary Brown Eggs - Large (L) 30s (Luzon)', 'sku' => 'LBA', 'qty' => 16, 'price' => '300.00']])]);
        $this->order('CRS45460');
        $this->order('CRS45501', ['shopify_customer_id' => '111', 'items' => json_encode([['title' => 'Ordinary Brown Eggs - Large (L) 30s (Luzon)', 'sku' => 'LBA', 'qty' => 1, 'price' => '300.00']])]); // someone else's
        $type = IssueType::where('code', 'returned_breakages')->value('id');
        $r = VoucherRequest::unguarded(fn () => VoucherRequest::create(['ticket_no' => 'RTV-1', 'customer_id' => $c->id, 'dr_no' => 'MADBDR1', 'customer_dr' => 'MADBDR1',
            'dr_date' => '2026-12-18', 'issue_type_id' => $type, 'pcs_claimed' => 6, 'source' => 'customer', 'stage' => 'issued']));
        DB::table('vouchers')->insert(['request_id' => $r->id, 'customer_id' => $c->id, 'dr_no' => 'MADBDR1', 'code' => 'MAD004902', 'amount' => '120.00',
            'status' => 'used', 'used_order_name' => 'CRS45460', 'created_at' => now(), 'updated_at' => now()]);
        $find = fn (string $q) => array_column($this->assertMaxQueries(2, fn () => $this->acting($c)->getJson('/api/my/orders?'.http_build_query(['q' => $q]))->assertOk())->json('orders'), 'name');

        $this->assertSame(['CRS45500'], $find('45500'));
        $this->assertSame(['CRS45500'], $find('#crs45500')); // a pasted "#", any case
        $this->assertSame(['CRS45500'], $find('brown eggs - large')); // an item, theirs only
        $this->assertSame(['CRS45460'], $find('MAD004902')); // the voucher used on it
        $this->assertSame([], $find('%'));
        $this->assertSame([], $find('CRS_5500')); // _ is literal
        $this->assertCount(2, $find('  '));
    }

    public function test_search_in_the_preview_looks_through_the_previewed_customers_orders(): void
    {
        $tester = $this->customer('S-TESTER', 'systembfpartner@bvapcloud.com');
        $real = $this->customer('9929405431999', 'gabriel@example.com');
        $this->order('CRS45500');
        $this->order('CRS1', ['shopify_customer_id' => 'S-TESTER']);
        $this->setting('preview_on', true);
        $this->setting('preview_customer', 'gabriel@example.com');
        $this->acting($tester)->postJson('/api/my/preview', ['on' => true])->assertOk();

        $res = $this->acting($tester)->getJson('/api/my/orders?q=CRS');
        $this->assertSame(['CRS45500'], array_column($res->json('orders'), 'name'));
        $this->assertSame($real->name, $res->json('customer')); // the receipt's Customer line names the previewed customer
    }

    public function test_a_customer_with_no_shopify_id_has_no_orders_for_one_query(): void
    {
        $c = $this->customer(null);
        $this->order('CRS1', ['shopify_customer_id' => null]);

        $this->assertSame([], $this->orders($c, 1));
        $this->assertSame($c->name, $this->acting($c)->getJson('/api/my/orders')->json('customer'));
    }

    public function test_staff_reach_neither_the_page_nor_the_list_and_never_see_the_tab(): void
    {
        $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

        $staff = fn () => $this->withSession(['login_web_'.sha1(SessionGuard::class) => $admin->id]);

        $this->assertNotContains('orders', array_column($staff()->getJson('/api/me')->assertOk()->json('pages'), 'key'));
        $staff()->getJson('/api/my/orders')->assertUnauthorized();
        $staff()->get('/my-orders')->assertRedirect();
    }

    public function test_the_customer_nav_has_orders_second(): void
    {
        $pages = $this->acting($this->customer())->getJson('/api/me')->assertOk()->json('pages');

        $this->assertSame(['home', 'orders', 'requests', 'vouchers'], array_column($pages, 'key'));
    }

    public function test_the_request_filed_on_an_order_and_the_voucher_used_on_it_show(): void
    {
        $c = $this->customer();
        $this->order('CRS1', ['discounts' => '120.00', 'total' => '18544.00']);
        $this->order('CRS2');
        $type = IssueType::where('code', 'returned_breakages')->value('id');
        $make = fn (array $over) => VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => 'RTV-'.++$this->n, 'customer_id' => $c->id, 'dr_no' => 'MADBDR'.$this->n, 'customer_dr' => 'MADBDR'.$this->n, 'shopify_order_name' => 'CRS1',
            'dr_date' => '2026-12-18', 'issue_type_id' => $type, 'pcs_claimed' => 6, 'source' => 'customer', 'stage' => 'filed', ...$over,
        ]));
        $old = $make(['stage' => 'issued']);
        $make(['stage' => 'rejected']); // closed: not the one shown
        $make(['shopify_order_name' => 'CRS2', 'stage' => 'covered']); // closed: CRS2 can still be reported
        DB::table('vouchers')->insert(['request_id' => $old->id, 'customer_id' => $c->id, 'dr_no' => $old->dr_no, 'code' => 'MAD004902', 'amount' => '120.00',
            'status' => 'used', 'used_order_name' => 'CRS1', 'created_at' => now(), 'updated_at' => now()]);

        [$one, $two] = $this->orders($c); // issue names from the warm cache

        $this->assertSame(['id' => $old->id, 'ticket' => $old->ticket_no, 'stage' => 'issued', 'pcs' => 6, 'issue' => 'Returned breakages'], $one['request']);
        $this->assertSame([['MAD004902'], '120.00', false], [$one['codes'], $one['discounts'], $one['can_report']]);
        $this->assertSame([null, true], [$two['request'], $two['can_report']]);
    }

    public function test_report_a_problem_counts_from_the_latest_delivery_and_turns_off(): void
    {
        $c = $this->customer();
        $this->order('CRS7', ['fulfilled_at' => '2026-11-01 12:00:00', 'delivered_on' => '2026-11-03', 'last_delivered_on' => '2026-12-16']); // a later part 7 days ago: in
        $this->order('CRS8', ['fulfilled_at' => '2026-12-10 12:00:00', 'delivered_on' => '2026-12-15', 'last_delivered_on' => '2026-12-15']); // 8 days ago: out
        $this->order('CRS9', ['fulfilled_at' => '2026-06-01 12:00:00']); // half a year ago, BOS never had it
        $this->order('CRS10', ['fulfilled_at' => '2026-11-01 12:00:00']); // no delivery yet, still looked for (under 60 days): in

        $this->assertSame(['CRS7' => true, 'CRS8' => false, 'CRS9' => false, 'CRS10' => true], array_column($this->orders($c), 'can_report', 'name'));

        $this->setting('report_window_on', false);
        $this->assertSame(['CRS7' => true, 'CRS8' => true, 'CRS9' => true, 'CRS10' => true], array_column($this->orders($c), 'can_report', 'name'));

        $this->setting('report_window_on', true);
        $this->setting('report_window_days', 30);
        $this->assertSame(['CRS7' => true, 'CRS8' => true, 'CRS9' => false, 'CRS10' => true], array_column($this->orders($c), 'can_report', 'name'));

        $this->setting('report_window_days', 365);
        $this->assertTrue(array_column($this->orders($c), 'can_report', 'name')['CRS9']); // never found: counted from the shipping
    }

    public function test_a_delivered_order_lights_all_four_steps_from_the_first_dr(): void
    {
        $c = $this->customer();
        $this->order('CRS1', ['delivered_on' => '2026-12-22', 'last_delivered_on' => '2026-12-23']);

        $o = $this->orders($c)[0];

        $this->assertSame(['delivered', 4, '2026-12-22T00:00:00+08:00'], [$o['state'], $o['at'], $o['delivered_on']]);
    }

    public function test_no_report_button_when_the_customer_role_may_not_file(): void
    {
        $c = $this->customer();
        $this->order('CRS1');
        $role = Role::where('code', 'customer')->value('id');
        DB::table('role_permissions')->where('role_id', $role)->whereIn('permission_id', DB::table('permissions')->where('code', 'requests.add')->pluck('id'))->delete();
        Cache::flush();
        CacheWarmer::run();

        $this->assertFalse($this->orders($c)[0]['can_report']);
    }

    public function test_the_report_window_settings_save_within_their_limits(): void
    {
        $this->assertSame([1, 365, null, null, true, false], [
            SettingRules::clean('report_window_days', '1'), SettingRules::clean('report_window_days', '365'),
            SettingRules::clean('report_window_days', '0'), SettingRules::clean('report_window_days', '366'),
            SettingRules::clean('report_window_on', 'on'), SettingRules::clean('report_window_on', 'off'),
        ]);
    }
}
