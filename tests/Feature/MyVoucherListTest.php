<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\IssueType;
use App\Models\Role;
use App\Models\User;
use App\Models\VoucherRequest;
use App\Support\CacheWarmer;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The customer's own Vouchers (slice 32a): what they see, what they never see, the totals and "Show more". */
class MyVoucherListTest extends TestCase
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

    /** A request with a voucher on it. */
    private function voucher(Customer $c, array $v = [], array $r = []): int
    {
        $this->n++;
        $req = VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-1-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "MADBDR000000{$this->n}", 'customer_dr' => "MADBDR000000{$this->n}", 'shopify_order_name' => 'CRS1',
            'dr_date' => '2026-12-18', 'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'), 'pcs_claimed' => 5,
            'source' => 'customer', 'stage' => 'issued', ...$r,
        ]));

        return DB::table('vouchers')->insertGetId(['request_id' => $req->id, 'customer_id' => $c->id, 'dr_no' => $req->dr_no, 'code' => 'MAD'.str_pad((string) $this->n, 6, '0', STR_PAD_LEFT), 'amount' => '120.00',
            'status' => 'active', 'issued_at' => now()->subMinutes(1000 - $this->n), 'created_at' => now(), 'updated_at' => now(), ...$v]);
    }

    private function list(Customer $c, string $query = '')
    {
        return $this->assertMaxQueries(3, fn () => $this->acting($c)->getJson('/api/my/vouchers'.$query)->assertOk());
    }

    public function test_the_shell_is_one_query_and_carries_no_data(): void
    {
        $c = $this->customer();
        $this->voucher($c, ['code' => 'SECRET001']);

        $this->assertMaxQueries(1, fn () => $this->acting($c)->get('/my-vouchers')->assertOk()->assertDontSee('SECRET001')->assertDontSee('MARIA SANTOS'));
    }

    public function test_a_customer_sees_only_their_own_ready_and_used_vouchers_newest_first(): void
    {
        $me = $this->customer();
        $other = $this->customer('other@example.com');
        $a = $this->voucher($me);
        $b = $this->voucher($me);
        $used = $this->voucher($me, ['status' => 'used', 'used_at' => '2026-12-20 10:00:00', 'used_order_name' => '#1001']);
        $this->voucher($other);
        $this->voucher($me, ['status' => 'pending']);
        $this->voucher($me, ['status' => 'failed']);
        $this->voucher($me); // its request is deleted below
        VoucherRequest::query()->latest('id')->first()->delete();
        $old = $this->voucher($me, [], ['source' => 'import']); // an old-sheet voucher is still theirs (user's decision, 2026-12-22)

        $r = $this->list($me);

        $this->assertSame([$old, $b, $a], array_column($r->json('ready.items'), 'id'));
        $this->assertSame([$used], array_column($r->json('used.items'), 'id'));
        $r->assertJsonPath('used.items.0.order', '#1001')->assertJsonPath('ready.total', 3)->assertJsonPath('used.total', 1);
    }

    public function test_the_totals_are_exact_strings_and_count_everything(): void
    {
        $c = $this->customer();
        $this->voucher($c, ['amount' => '120.10']);
        $this->voucher($c, ['amount' => '0.20']);
        $this->voucher($c, ['amount' => '1234.50', 'status' => 'used', 'used_at' => now()]);

        $r = $this->list($c);

        $r->assertJsonPath('counts.ready', ['n' => 2, 'amt' => '120.30'])
            ->assertJsonPath('counts.used', ['n' => 1, 'amt' => '1234.50'])
            ->assertJsonPath('counts.issued', '1354.80')
            ->assertJsonPath('counts.search', false);
    }

    public function test_a_ticket_carries_only_what_a_customer_may_see(): void
    {
        $c = $this->customer();
        $this->voucher($c, ['shopify_discount_id' => 'gid://shopify/DiscountCodeNode/1', 'error' => 'secret error']);

        $r = $this->list($c);

        $this->assertSame(['amount', 'code', 'id', 'issue', 'issued_at', 'order', 'pcs', 'used_at'], collect(array_keys($r->json('ready.items.0')))->sort()->values()->all());
        $r->assertJsonPath('ready.items.0.pcs', 5)->assertJsonPath('ready.items.0.issue', 'Returned breakages');
        $this->assertStringNotContainsString('gid://', $r->getContent());
        $this->assertStringNotContainsString('secret error', $r->getContent());
        $this->assertDoesNotMatchRegularExpression('/bos|erp|approv|ticket|RTV-/i', $r->getContent());
    }

    public function test_the_search_follows_code_and_order_and_leaves_the_totals_alone(): void
    {
        $c = $this->customer();
        $this->voucher($c, ['code' => 'MAD000111']);
        $this->voucher($c, ['code' => 'MAD000222']);
        $this->voucher($c, ['status' => 'used', 'used_at' => now(), 'used_order_name' => '#5555']);

        $r = $this->list($c, '?q=000222');
        $this->assertSame(['MAD000222'], array_column($r->json('ready.items'), 'code'));
        $r->assertJsonPath('ready.total', 1)->assertJsonPath('used.total', 0)->assertJsonPath('counts.ready.n', 2);

        $this->list($c, '?q=5555')->assertJsonPath('used.total', 1)->assertJsonPath('ready.total', 0);
        $this->list($c, '?q=%')->assertJsonPath('ready.total', 0)->assertJsonPath('used.total', 0); // a literal percent sign, not "everything"
    }

    public function test_show_more_asks_for_a_longer_list_and_the_search_box_shows_past_8(): void
    {
        $c = $this->customer();
        foreach (range(1, 9) as $i) {
            $this->voucher($c);
        }
        foreach (range(1, 3) as $i) {
            $this->voucher($c, ['status' => 'used', 'used_at' => now()->subDays($i)]);
        }

        $r = $this->list($c, '?ready=4&used=2');
        $r->assertJsonCount(4, 'ready.items')->assertJsonPath('ready.total', 9)->assertJsonCount(2, 'used.items')->assertJsonPath('used.total', 3)->assertJsonPath('counts.search', true);
        $this->assertSame(array_column($this->list($c)->json('ready.items'), 'id')[0], array_column($r->json('ready.items'), 'id')[0]);
        $this->list($c, '?ready=9999&used=0')->assertJsonCount(9, 'ready.items')->assertJsonCount(1, 'used.items'); // clamped to 1 to 500
    }

    public function test_a_customer_with_no_vouchers_gets_an_empty_wallet(): void
    {
        $this->list($this->customer())->assertJsonPath('counts.issued', '0.00')->assertJsonPath('ready.items', [])->assertJsonPath('used.total', 0);
    }

    public function test_staff_and_customers_cannot_use_each_others_routes(): void
    {
        $c = $this->customer();
        $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

        $this->actingAs($admin)->getJson('/api/my/vouchers')->assertUnauthorized();
        $this->actingAs($admin)->get('/my-vouchers')->assertRedirect();
        app('auth')->forgetGuards();
        $this->acting($c)->getJson('/api/vouchers')->assertUnauthorized();
        $this->flushSession();
        app('auth')->forgetGuards();
        $this->getJson('/api/my/vouchers')->assertUnauthorized();
    }

    public function test_the_customer_role_decides_whether_the_page_opens(): void
    {
        $c = $this->customer();
        DB::table('role_permissions')->where('role_id', Role::customerId())
            ->whereIn('permission_id', DB::table('permissions')->where('code', 'vouchers.view')->pluck('id'))->delete();
        Role::forgetCache();
        CacheWarmer::run();

        $this->acting($c)->getJson('/api/my/vouchers')->assertForbidden();
        $this->acting($c)->get('/my-vouchers')->assertForbidden();
        $this->acting($c)->getJson('/api/me')->assertOk()->assertJsonCount(3, 'pages'); // Home, Orders and Requests
    }

    public function test_after_a_cache_clear_the_warm_up_keeps_the_routes_within_budget(): void
    {
        $c = $this->customer();
        $this->voucher($c);
        Cache::flush();
        CacheWarmer::run();

        $this->list($c);
        $this->assertMaxQueries(1, fn () => $this->acting($c)->get('/my-vouchers')->assertOk());
    }
}
