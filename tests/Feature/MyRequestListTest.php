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

/** The customer's own Requests (slice 31a): the list, who sees what, and the wall between customers and staff. */
class MyRequestListTest extends TestCase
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

    /** Signed in the way a real browser is: an id in the session, so auth costs its real query. */
    private function acting(Customer $c): static
    {
        app('auth')->forgetGuards();

        return $this->withSession(['login_customer_'.sha1(SessionGuard::class) => $c->id]);
    }

    private function staff(string $role = 'admin'): User
    {
        return User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
    }

    private function req(Customer $c, array $over = []): VoucherRequest
    {
        $this->n++;

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-1-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "MADBDR000000{$this->n}", 'customer_dr' => "MADBDR000000{$this->n}", 'shopify_order_name' => 'CRS1',
            'dr_date' => '2026-12-18', 'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'), 'pcs_claimed' => 5,
            'source' => 'customer', 'stage' => 'filed', ...$over,
        ]));
    }

    private function voucher(VoucherRequest $r, array $over = []): void
    {
        DB::table('vouchers')->insert(['request_id' => $r->id, 'customer_id' => $r->customer_id, 'dr_no' => $r->dr_no, 'code' => 'MAD00'.$r->id, 'amount' => '120.00', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(), ...$over]);
    }

    private function list(Customer $c, string $query = '')
    {
        return $this->assertMaxQueries(3, fn () => $this->acting($c)->getJson('/api/my/requests'.$query)->assertOk());
    }

    public function test_the_shell_is_one_query_and_me_lists_the_customers_pages(): void
    {
        $c = $this->customer();

        $this->assertMaxQueries(1, fn () => $this->acting($c)->get('/my-requests')->assertOk()->assertDontSee('MARIA SANTOS'));
        $me = $this->assertMaxQueries(1, fn () => $this->acting($c)->getJson('/api/me')->assertOk());

        $me->assertJsonPath('role', 'Customer')->assertJsonPath('find', false);
        $this->assertSame(['home' => '/home', 'orders' => '/my-orders', 'requests' => '/my-requests', 'vouchers' => '/my-vouchers'], array_column($me->json('pages'), 'url', 'key'));
    }

    public function test_a_customer_sees_only_their_own_requests_newest_first(): void
    {
        $me = $this->customer();
        $other = $this->customer('other@example.com');
        $a = $this->req($me);
        $b = $this->req($me, ['source' => 'ra']);
        $this->req($other);
        $this->req($me, ['source' => 'import']);
        $this->req($me)->delete();

        $r = $this->list($me);

        $this->assertSame([$b->id, $a->id], array_column($r->json('items'), 'id'));
        $r->assertJsonPath('total', 2);
    }

    public function test_each_stage_has_its_line_and_dots(): void
    {
        $c = $this->customer();
        $as = User::factory()->create(['name' => 'Ana Reyes']);
        $stages = [
            ['filed', ['account_specialist_id' => $as->id], 'Ana is checking it', 1],
            ['filed', [], 'We’re checking it', 1],
            ['returned', [], 'Needs a fix from you', 1],
            ['endorsed', [], 'Logistics is setting the amount', 2],
            ['approved', [], 'Approved. Your voucher is being made', 3],
            ['issued', ['amount_approved' => '1234.50'], '₱1,234.50 voucher ready', 4],
            ['used', [], 'Used on order #1001', 4],
            ['used', [], 'Used on Dec 20', 4],
            ['used', [], 'Used', 4],
            ['rejected', [], 'Closed', -1],
            ['covered', [], 'Closed. Another request covers this delivery', -1],
        ];
        $ids = [];
        foreach ($stages as $i => [$stage, $over]) {
            $r = $this->req($c, ['stage' => $stage, ...$over]);
            $ids[$r->id] = $stages[$i];
            if ($i === 6) {
                $this->voucher($r, ['status' => 'used', 'used_order_name' => '#1001', 'used_at' => '2026-12-20 10:00:00']);
            }
            if ($i === 7) {
                $this->voucher($r, ['status' => 'used', 'used_at' => '2026-12-20 10:00:00']);
            }
        }

        foreach ($this->list($c)->json('items') as $row) {
            $this->assertSame([$ids[$row['id']][2], $ids[$row['id']][3]], [$row['line'], $row['at']], $row['stage']);
        }
    }

    public function test_remarks_only_come_with_a_returned_or_closed_request(): void
    {
        $c = $this->customer();
        $this->req($c, ['stage' => 'returned', 'remarks' => 'Photo is blurry.']);
        $this->req($c, ['stage' => 'rejected', 'remarks' => 'Not our delivery.']);
        $this->req($c, ['stage' => 'filed', 'remarks' => 'Logistics note for the AS']); // sent back to the AS: internal

        $items = collect($this->list($c)->json('items'))->pluck('remarks', 'stage');

        $this->assertEquals(['returned' => 'Photo is blurry.', 'rejected' => 'Not our delivery.', 'filed' => null], $items->all());
    }

    public function test_nothing_from_bos_or_staff_leaves_the_server(): void
    {
        $c = $this->customer();
        $r = $this->req($c, ['stage' => 'issued', 'amount_approved' => '120.00', 'erp_status' => 'ok', 'amount_computed' => '99.00', 'notes' => 'private']);
        $this->voucher($r);

        $json = $this->list($c)->getContent();

        foreach (['erp', 'bos', 'amount_computed', 'MAD00', 'private', 'auto', 'source', 'dr'] as $word) {
            $this->assertStringNotContainsString($word, $json, $word);
        }
        $this->assertSame(['at', 'filed_at', 'id', 'issue', 'line', 'pcs', 'remarks', 'stage', 'ticket'], collect($this->list($c)->json('items.0'))->keys()->sort()->values()->all());
    }

    public function test_search_and_paging(): void
    {
        $c = $this->customer();
        foreach (range(1, 12) as $i) {
            $this->req($c, ['ticket_no' => "RTV-7-{$i}", 'shopify_order_name' => $i === 3 ? 'CRS77' : 'CRS1']);
        }

        $this->list($c)->assertJsonPath('total', 12)->assertJsonPath('pages', 2)->assertJsonCount(10, 'items');
        $this->list($c, '?page=2')->assertJsonCount(2, 'items')->assertJsonPath('page', 2);
        $this->list($c, '?page=99')->assertJsonPath('page', 2);
        $this->list($c, '?q=CRS77')->assertJsonPath('total', 1);
        $this->list($c, '?q=RTV-7-12')->assertJsonPath('total', 1);
        $this->list($c, '?q=%25')->assertJsonPath('total', 0); // a literal %, not "everything"
    }

    public function test_staff_and_customers_cannot_use_each_others_routes(): void
    {
        $c = $this->customer();
        $this->req($c);
        $admin = $this->staff();

        $this->actingAs($admin)->getJson('/api/my/requests')->assertUnauthorized();
        $this->actingAs($admin)->get('/my-requests')->assertRedirect();
        app('auth')->forgetGuards();
        $this->acting($c)->getJson('/api/requests')->assertUnauthorized();
        $this->acting($c)->get('/requests')->assertRedirect();
        $this->flushSession();
        app('auth')->forgetGuards();
        $this->getJson('/api/my/requests')->assertUnauthorized();
    }

    public function test_the_customer_role_decides_whether_the_page_opens(): void
    {
        $c = $this->customer();
        DB::table('role_permissions')->where('role_id', Role::customerId())
            ->whereIn('permission_id', DB::table('permissions')->where('code', 'requests.view')->pluck('id'))->delete();
        Role::forgetCache();
        CacheWarmer::run();

        $this->acting($c)->getJson('/api/my/requests')->assertForbidden();
        $this->acting($c)->getJson('/api/me')->assertOk()->assertJsonPath('pages.0.key', 'home')->assertJsonCount(3, 'pages'); // Home, Orders and Vouchers: only Requests went
    }

    public function test_after_a_cache_clear_the_warm_up_keeps_the_customer_routes_within_budget(): void
    {
        $c = $this->customer();
        $this->req($c);
        Cache::flush();

        CacheWarmer::run();

        $this->assertMaxQueries(1, fn () => $this->acting($c)->getJson('/api/me')->assertOk());
        $this->list($c);
    }
}
