<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\IssueType;
use App\Models\Role;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherRequest;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** The staff Vouchers page (slice 26a): the shell and GET /api/vouchers. Read only: Resend email is tested in ResendVoucherEmailTest. */
class VoucherListTest extends TestCase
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

    /** One request with a voucher: [status, amount, customer name, email, issued at, used order, AS, stage]. */
    private function voucher(string $status = 'active', string $amount = '100.00', string $name = 'Maria Santos', ?string $email = null, string $issued = '2026-12-10 09:00:00',
        ?string $order = null, ?User $as = null, ?string $code = null): Voucher
    {
        $this->n++;
        $email ??= "c{$this->n}@example.com";
        $c = Customer::firstOrCreate(['email' => $email], ['name' => $name]);
        $r = VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-{$this->n}-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "DR{$this->n}", 'customer_dr' => "DR{$this->n}",
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-01', 'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'),
            'pcs_claimed' => 12, 'source' => 'customer', 'stage' => $status === 'used' ? 'used' : ($status === 'active' ? 'issued' : 'approved'),
            'account_specialist_id' => $as?->id, 'approved_by' => $as?->id, 'approved_at' => $issued,
        ]));

        return Voucher::unguarded(fn () => Voucher::create([
            'request_id' => $r->id, 'customer_id' => $c->id, 'dr_no' => "DR{$this->n}", 'code' => $code ?? 'MAD00'.str_pad((string) $this->n, 4, '0', STR_PAD_LEFT),
            'amount' => $amount, 'status' => $status, 'issued_at' => $issued, 'used_at' => $status === 'used' ? '2026-12-15 10:00:00' : null, 'used_order_name' => $order,
        ]));
    }

    private function list(string $query = '', string $role = 'admin')
    {
        $user = $this->staff($role);

        return $this->assertMaxQueries(3, fn () => $this->acting($user)->getJson('/api/vouchers'.$query)->assertOk());
    }

    public function test_only_vouchers_view_opens_the_page_and_the_list(): void
    {
        $this->getJson('/api/vouchers')->assertUnauthorized();
        $this->get('/vouchers')->assertRedirect('/login');

        $nobody = Role::forceCreate(['code' => 'plain', 'name' => 'Plain']);
        $user = User::factory()->create(['role_id' => $nobody->id]);
        $this->acting($user)->getJson('/api/vouchers')->assertForbidden();
        $this->acting($user)->get('/vouchers')->assertForbidden();

        foreach (['admin', 'logistics', 'account_specialist'] as $role) {
            $this->acting($this->staff($role))->get('/vouchers')->assertOk()->assertSee('<main id="main"', false)->assertSee('data-k="vouchers"', false);
        }
    }

    public function test_the_page_shell_costs_one_query_and_the_nav_lists_vouchers(): void
    {
        $admin = $this->staff('admin');
        $admin->hasPermission('anything'); // warm the role cache

        $this->assertMaxQueries(1, fn () => $this->acting($admin)->get('/vouchers')->assertOk());
        $this->acting($admin)->getJson('/api/me')->assertJsonFragment(['label' => 'Vouchers']);
    }

    public function test_the_list_is_three_queries_and_has_the_fields_the_screen_shows(): void
    {
        $as = $this->staff('account_specialist');
        $v = $this->voucher('active', '1234.50', 'Maria Santos', 'maria@example.com', '2026-12-10 09:00:00', null, $as, 'MAD004902');

        $r = $this->list()->json();

        $this->assertSame(1, $r['total']);
        $this->assertEquals(['id' => $v->id, 'code' => 'MAD004902', 'amount' => '1234.50', 'used' => false, 'order' => null, 'customer' => 'Maria Santos',
            'email' => 'maria@example.com', 'request' => $v->request_id, 'ticket' => $r['vouchers'][0]['ticket'], 'approver' => $as->name, 'resend' => true,
            'issued' => $r['vouchers'][0]['issued'], 'used_at' => null, 'approved_at' => $r['vouchers'][0]['approved_at']], $r['vouchers'][0]);
        $this->assertNotNull($r['vouchers'][0]['issued']);
    }

    public function test_only_ready_and_used_vouchers_are_listed_and_the_cards_add_up(): void
    {
        $this->voucher('active', '100.00');
        $this->voucher('active', '50.25');
        $this->voucher('used', '200.00', order: 'CRS4001');
        $this->voucher('pending', '999.00');
        $this->voucher('failed', '888.00');

        $r = $this->list()->json();

        $this->assertSame(3, $r['total']);
        $this->assertSame(['n' => 3, 'amt' => '350.25'], $r['counts']['all']);
        $this->assertSame(['n' => 2, 'amt' => '150.25'], $r['counts']['ready']);
        $this->assertSame(['n' => 1, 'amt' => '200.00'], $r['counts']['used']);
        // Ready first, then used
        $this->assertSame([false, false, true], array_column($r['vouchers'], 'used'));
    }

    public function test_the_status_filter_keeps_all_three_cards(): void
    {
        $this->voucher('active', '100.00');
        $this->voucher('used', '200.00', order: 'CRS4001');

        $used = $this->list('?status=used')->json();
        $this->assertSame(1, $used['total']);
        $this->assertTrue($used['vouchers'][0]['used']);
        $this->assertSame('CRS4001', $used['vouchers'][0]['order']);
        $this->assertSame(2, $used['counts']['all']['n']);

        $ready = $this->list('?status=ready')->json();
        $this->assertSame(1, $ready['total']);
        $this->assertFalse($ready['vouchers'][0]['used']);
        $this->assertTrue($ready['vouchers'][0]['resend']); // admin holds vouchers.resend

        $this->assertSame(2, $this->list('?status=nonsense')->json('total'));
    }

    public function test_search_matches_code_name_email_and_order_and_the_cards_follow_it(): void
    {
        $this->voucher('active', '100.00', 'Maria Santos', 'maria@example.com', code: 'MAD001111');
        $this->voucher('used', '40.00', 'Jose Reyes', 'jose@shop.ph', order: 'CRS9988', code: 'DDS002222');
        $this->voucher('active', '10.00', 'Ana Cruz', 'ana@example.com', code: 'BBB003333');

        $this->assertSame(['MAD001111'], array_column($this->list('?q=MAD0011')->json('vouchers'), 'code'));
        $this->assertSame(['DDS002222'], array_column($this->list('?q=reyes')->json('vouchers'), 'code'));
        $this->assertSame(['DDS002222'], array_column($this->list('?q=shop.ph')->json('vouchers'), 'code'));
        $this->assertSame(['DDS002222'], array_column($this->list('?q=CRS9988')->json('vouchers'), 'code'));

        $cards = $this->list('?q=example.com')->json('counts');
        $this->assertSame(2, $cards['all']['n']);
        $this->assertSame(0, $cards['used']['n']);
        $this->assertSame('110.00', $cards['ready']['amt']);
    }

    public function test_search_treats_percent_and_underscore_as_plain_text(): void
    {
        $this->voucher('active', '100.00', 'Maria Santos');
        $this->voucher('active', '100.00', '100% Eggs', 'eggs@example.com');

        $this->assertSame(1, $this->list('?q=%25')->json('total'));
        $this->assertSame(0, $this->list('?q=_')->json('total'));
    }

    public function test_sorting_and_paging(): void
    {
        foreach (range(1, 12) as $i) {
            $this->voucher('active', (string) ($i * 10).'.00', "Cust {$i}", "x{$i}@example.com", sprintf('2026-12-%02d 09:00:00', $i), code: 'V'.str_pad((string) $i, 3, '0', STR_PAD_LEFT));
        }

        $first = $this->list()->json();
        $this->assertSame(12, $first['total']);
        $this->assertSame(2, $first['pages']);
        $this->assertCount(10, $first['vouchers']);
        $this->assertSame('V012', $first['vouchers'][0]['code']); // newest first at the start

        $page2 = $this->list('?page=2')->json();
        $this->assertSame(['V002', 'V001'], array_column($page2['vouchers'], 'code'));
        $this->assertSame(2, $this->list('?page=99')->json('page')); // past the end is the last page

        $this->assertSame('120.00', $this->list('?sort=amount&dir=desc')->json('vouchers.0.amount'));
        $this->assertSame('10.00', $this->list('?sort=amount&dir=asc')->json('vouchers.0.amount'));
        $this->assertSame('V001', $this->list('?sort=code&dir=asc')->json('vouchers.0.code'));
        $this->assertSame('Cust 9', $this->list('?sort=name&dir=desc')->json('vouchers.0.customer'));
        $this->assertSame('V012', $this->list('?sort=bogus')->json('vouchers.0.code')); // an unknown key is the start
    }

    public function test_an_account_specialist_sees_only_their_own_vouchers_and_admin_and_logistics_see_all(): void
    {
        $mine = $this->staff('account_specialist');
        $other = $this->staff('account_specialist');
        $this->voucher('active', '10.00', code: 'MINE01', as: $mine);
        $this->voucher('active', '20.00', code: 'OTHER1', as: $other);
        $this->voucher('active', '30.00', code: 'NOBODY', as: null);

        $this->assertMaxQueries(3, function () use ($mine) {
            $r = $this->acting($mine)->getJson('/api/vouchers')->assertOk()->json();
            $this->assertSame(['MINE01'], array_column($r['vouchers'], 'code'));
            $this->assertSame('10.00', $r['counts']['all']['amt']); // the cards are scoped too
        });

        foreach (['admin', 'logistics'] as $role) {
            $this->assertSame(3, $this->list('', $role)->json('total'));
        }
    }

    public function test_a_deleted_request_takes_its_voucher_off_the_list(): void
    {
        $v = $this->voucher('active');
        VoucherRequest::whereKey($v->request_id)->first()->delete();

        $this->assertSame(0, $this->list()->json('total'));
    }

    public function test_resend_shows_only_for_a_ready_voucher_and_someone_who_may_resend(): void
    {
        $this->voucher('active', code: 'READY1');
        $this->voucher('used', code: 'USED01', order: 'CRS1');

        $byCode = fn ($r) => array_column($r->json('vouchers'), 'resend', 'code');

        $this->assertSame(['READY1' => true, 'USED01' => false], $byCode($this->list()));
        // Logistics sees every voucher but holds no vouchers.resend
        $this->assertSame(['READY1' => false, 'USED01' => false], $byCode($this->list('', 'logistics')));
    }
}
