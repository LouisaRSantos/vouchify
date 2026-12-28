<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\IssueType;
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
            'issued' => $r['vouchers'][0]['issued'], 'used_at' => null, 'approved_at' => $r['vouchers'][0]['approved_at'], 'flag' => false, 'looked' => null], $r['vouchers'][0]);
        $this->assertNotNull($r['vouchers'][0]['issued']);
    }

    public function test_a_voucher_the_system_approved_says_so_and_an_old_one_without_a_name_does_not(): void
    {
        foreach ([['auto_validated' => true], ['auto_validated' => true, 'source' => 'import'], []] as $i => $with) {
            $v = $this->voucher(issued: "2026-12-1{$i} 09:00:00");
            VoucherRequest::whereKey($v->request_id)->update($with + ['approved_by' => null]);
        }

        $this->assertSame([null, null, 'The system'], array_column($this->list()->json('vouchers'), 'approver')); // newest first
    }

    public function test_needs_a_look_counts_ready_vouchers_from_the_flag_amount_and_filters_the_list(): void
    {
        $big = $this->voucher('active', '285950.00', 'Ana Cruz', code: 'SDQ285950');
        $this->voucher('active', '20000.00'); // exactly the amount: flagged
        $this->voucher('active', '19999.99');
        $this->voucher('used', '90000.00', order: 'CRS4001'); // used: not Ready, not flagged
        $this->voucher('pending', '90000.00'); // not listed

        $r = $this->list()->json();
        $this->assertSame(['n' => 2, 'amt' => '305950.00'], $r['counts']['flag']);
        $this->assertSame('20000.00', $r['flag_from']);
        $this->assertSame([true, true, false], collect($r['vouchers'])->where('used', false)->sortByDesc('amount')->pluck('flag')->values()->all());

        $f = $this->list('?status=flag')->json();
        $this->assertSame(2, $f['total']);
        $this->assertSame(['285950.00', '20000.00'], collect($f['vouchers'])->pluck('amount')->sortDesc()->values()->all());
        $this->assertSame(1, $this->list('?status=flag&view=customers&q=Ana')->json('total'));
        $this->assertSame($big->code, $this->list('?status=flag&q=SDQ')->json('vouchers.0.code'));
    }

    public function test_by_customer_sends_the_flag_amount_and_what_the_person_may_do_like_the_list(): void
    {
        $this->voucher('active', '285950.00', 'Ana Cruz');

        foreach (['admin', 'logistics'] as $role) {
            $list = $this->list('', $role)->json();
            $groups = $this->list('?view=customers', $role)->json();
            $this->assertSame('20000.00', $groups['flag_from']);
            $this->assertSame($list['can'], $groups['can']);
            $this->assertSame($role === 'admin', $groups['can']['check']);
        }
    }

    public function test_the_flag_amount_setting_moves_the_flag(): void
    {
        $this->voucher('active', '5000.00');
        $this->voucher('active', '30000.00');
        Setting::updateOrCreate(['key' => 'voucher_flag_amount'], ['value' => '4000.00']);
        SettingRules::forget();
        SettingRules::all(); // warm, as `vouchify:warm-cache` does: a page never fills the cache

        $this->assertSame(2, $this->list()->json('counts.flag.n'));
        $this->assertSame('4000.00', $this->list()->json('flag_from'));
    }

    public function test_an_admin_marks_a_flagged_voucher_as_checked_and_it_stops_counting(): void
    {
        $v = $this->voucher('active', '285950.00');
        $admin = $this->staff('admin');

        $r = $this->assertMaxQueries(2, fn () => $this->acting($admin)->postJson("/api/vouchers/{$v->id}/check")->assertOk());
        $this->assertSame($admin->name, $r->json('by'));
        $this->assertSame($admin->id, (int) $v->fresh()->looked_by);
        $this->assertSame('active', $v->fresh()->status); // the voucher itself is not touched
        $this->assertDatabaseHas('activity_logs', ['action' => 'voucher.checked', 'actor_id' => $admin->id]);

        $row = $this->list()->json();
        $this->assertSame(0, $row['counts']['flag']['n']);
        $this->assertFalse($row['vouchers'][0]['flag']);
        $this->assertSame($admin->name, $row['vouchers'][0]['looked']['by']);
        $this->assertSame(['all' => 1, 'ready' => 1], ['all' => $row['counts']['all']['n'], 'ready' => $row['counts']['ready']['n']]);

        $this->acting($admin)->postJson("/api/vouchers/{$v->id}/check")->assertStatus(409); // a second click changes nothing
    }

    public function test_only_a_flagged_ready_voucher_can_be_marked_and_only_by_someone_allowed(): void
    {
        $small = $this->voucher('active', '100.00');
        $used = $this->voucher('used', '90000.00', order: 'CRS4001');
        $big = $this->voucher('active', '90000.00');

        $admin = $this->staff('admin');
        $this->acting($admin)->postJson("/api/vouchers/{$small->id}/check")->assertStatus(409);
        $this->acting($admin)->postJson("/api/vouchers/{$used->id}/check")->assertStatus(409);
        $this->acting($admin)->postJson('/api/vouchers/999999/check')->assertStatus(409);

        foreach (['account_specialist', 'logistics'] as $role) {
            $this->acting($this->staff($role))->postJson("/api/vouchers/{$big->id}/check")->assertForbidden();
        }
        $this->assertNull($big->fresh()->looked_at);
        $this->assertTrue($this->list(role: 'logistics')->json('counts.flag.n') === 1 && $this->list(role: 'logistics')->json('can.check') === false);
        $this->assertTrue($this->list()->json('can.check') && $this->list()->json('can.limit'));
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

    /** QA-14: the totals, the page, the groups and the picker each read the vouchers their own way; a deleted request is in none of them. */
    public function test_a_deleted_request_is_left_out_everywhere_for_every_role(): void
    {
        $as = $this->staff('account_specialist');
        foreach (['kept@example.com' => '100.00', 'gone@example.com' => '900.00'] as $email => $amount) {
            $v = $this->voucher(amount: $amount, email: $email);
            VoucherRequest::whereKey($v->request_id)->update(['account_specialist_id' => $as->id, 'deleted_at' => $email === 'gone@example.com' ? now() : null]);
        }

        foreach ([$as, $this->staff('admin'), $this->staff('logistics')] as $user) {
            foreach (['', '?sort=name', '?q=example.com', '?q=example.com&sort=name&dir=asc', '?status=ready'] as $query) {
                $r = $this->acting($user)->getJson('/api/vouchers'.$query)->assertOk()->assertJsonPath('counts.all', ['n' => 1, 'amt' => '100.00'])->assertJsonPath('total', 1);
                $this->assertSame(['kept@example.com'], array_column($r->json('vouchers'), 'email'), $user->role->code.$query);
            }
            $groups = $this->acting($user)->getJson('/api/vouchers?view=customers&status=ready')->assertJsonPath('total', 1)->json('groups');
            $this->assertSame([['kept@example.com', 1, '100.00']], array_map(fn ($g) => [$g['email'], $g['n'], $g['usable']], $groups));
            $this->assertSame(['kept@example.com'], array_column($this->acting($user)->getJson('/api/vouchers/customers')->json('customers'), 'email'));
        }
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

    // ----- slice 26b: pickers, chips, By customer -----

    private function picker(string $query = '', string $role = 'admin')
    {
        $user = $this->staff($role);

        return $this->assertMaxQueries(2, fn () => $this->acting($user)->getJson('/api/vouchers/customers'.$query)->assertOk());
    }

    private function customerId(string $email): int
    {
        return Customer::where('email', $email)->value('id');
    }

    public function test_the_customers_filter_keeps_those_customers_and_the_cards_follow(): void
    {
        $this->voucher('active', '100.00', 'Maria Santos', 'maria@example.com', code: 'MARIA1');
        $this->voucher('used', '40.00', 'Maria Santos', 'maria@example.com', order: 'CRS1', code: 'MARIA2');
        $this->voucher('active', '10.00', 'Jose Reyes', 'jose@example.com', code: 'JOSE01');
        $this->voucher('active', '5.00', 'Ana Cruz', 'ana@example.com', code: 'ANA001');
        $maria = $this->customerId('maria@example.com');
        $jose = $this->customerId('jose@example.com');

        $one = $this->list("?customers={$maria}")->json();
        $this->assertEqualsCanonicalizing(['MARIA1', 'MARIA2'], array_column($one['vouchers'], 'code'));
        $this->assertSame(['n' => 2, 'amt' => '140.00'], $one['counts']['all']);
        $this->assertSame(['n' => 1, 'amt' => '40.00'], $one['counts']['used']);

        $two = $this->list("?customers={$maria},{$jose}")->json();
        $this->assertSame(3, $two['total']);

        // numbers only: junk, zero and negative ids are dropped, and an array value is ignored
        $this->assertSame(2, $this->list("?customers=abc,0,-4,{$maria}")->json('total'));
        $this->assertSame(4, $this->list('?customers[]='.$maria)->json('total'));
        // more than 50 ids do not break it (only the first 50 count)
        $many = implode(',', range(1000, 1060)).",{$maria}";
        $this->assertSame(0, $this->list("?customers={$many}")->json('total'));
    }

    public function test_the_days_filter_counts_today_and_the_days_before_it(): void
    {
        $today = now()->startOfDay();
        $this->voucher('active', '1.00', issued: $today->copy()->addMinutes(30)->toDateTimeString(), code: 'D00');
        $this->voucher('active', '2.00', issued: $today->copy()->subDays(6)->addHours(12)->toDateTimeString(), code: 'D06'); // the 7th day back: in
        $this->voucher('active', '4.00', issued: $today->copy()->subDays(7)->addHours(12)->toDateTimeString(), code: 'D07'); // one day too old for 7
        $this->voucher('active', '8.00', issued: $today->copy()->subDays(29)->addHours(12)->toDateTimeString(), code: 'D29');
        $this->voucher('active', '16.00', issued: $today->copy()->subDays(60)->toDateTimeString(), code: 'D60');
        $this->voucher('active', '32.00', issued: $today->copy()->subDays(200)->toDateTimeString(), code: 'D200');

        $codes = fn (string $q) => array_column($this->list($q)->json('vouchers'), 'code');

        $this->assertEqualsCanonicalizing(['D00', 'D06'], $codes('?days=7'));
        $this->assertEqualsCanonicalizing(['D00', 'D06', 'D07', 'D29'], $codes('?days=30'));
        $this->assertEqualsCanonicalizing(['D00', 'D06', 'D07', 'D29', 'D60'], $codes('?days=90'));
        $this->assertCount(6, $codes('?days=5')); // not one of 7, 30, 90: ignored
        $this->assertCount(6, $codes('?days=0'));
        $this->assertSame('3.00', $this->list('?days=7')->json('counts.all.amt')); // the cards follow
    }

    public function test_by_customer_groups_the_vouchers_biggest_usable_first_in_three_queries(): void
    {
        $this->voucher('active', '100.00', 'Maria Santos', 'maria@example.com');
        $this->voucher('active', '50.00', 'Maria Santos', 'maria@example.com');
        $this->voucher('used', '30.00', 'Maria Santos', 'maria@example.com', order: 'CRS1');
        $this->voucher('active', '500.00', 'Jose Reyes', 'jose@example.com');
        $this->voucher('used', '70.00', 'Ana Cruz', 'ana@example.com');
        $this->voucher('pending', '999.00', 'Never Seen', 'never@example.com');

        $r = $this->list('?view=customers')->json();

        $this->assertSame(3, $r['total']);
        $this->assertSame([], $r['vouchers']);
        $this->assertSame(['Jose Reyes', 'Maria Santos', 'Ana Cruz'], array_column($r['groups'], 'name'));
        $this->assertSame(['id' => $this->customerId('maria@example.com'), 'name' => 'Maria Santos', 'email' => 'maria@example.com', 'n' => 3,
            'total' => '180.00', 'usable' => '150.00', 'used' => '30.00'], $r['groups'][1]);
        $this->assertSame(['usable' => '0.00', 'used' => '70.00'], ['usable' => $r['groups'][2]['usable'], 'used' => $r['groups'][2]['used']]);
        $this->assertSame(3, $r['counts']['ready']['n']); // the cards do not change with the view
    }

    public function test_by_customer_follows_the_status_search_and_the_other_filters(): void
    {
        $this->voucher('active', '100.00', 'Maria Santos', 'maria@example.com');
        $this->voucher('used', '30.00', 'Maria Santos', 'maria@example.com', order: 'CRS1');
        $this->voucher('active', '500.00', 'Jose Reyes', 'jose@example.com');
        $this->voucher('used', '70.00', 'Ana Cruz', 'ana@example.com');

        $names = fn (string $q) => array_column($this->list('?view=customers'.$q)->json('groups'), 'name');

        // only customers that have a voucher in that status, counted and totalled over those vouchers
        $this->assertEqualsCanonicalizing(['Maria Santos', 'Ana Cruz'], $names('&status=used'));
        $this->assertSame(2, $this->list('?view=customers&status=used')->json('total'));
        $this->assertEqualsCanonicalizing(['Maria Santos', 'Jose Reyes'], $names('&status=ready'));
        $this->assertSame(1, $this->list('?view=customers&status=used&q=Ana')->json('total'));
        $this->assertSame(['Jose Reyes'], $names('&customers='.$this->customerId('jose@example.com')));
        $this->assertSame([], $names('&q=zzzz'));
        $maria = array_values(array_filter($this->list('?view=customers&status=ready')->json('groups'), fn ($g) => $g['name'] === 'Maria Santos'))[0];
        $this->assertSame(1, $maria['n']); // the ready ones only
    }

    public function test_by_customer_pages_ten_customers_at_a_time(): void
    {
        foreach (range(1, 12) as $i) {
            $this->voucher('active', (string) ($i * 10).'.00', "Cust {$i}", "x{$i}@example.com");
        }

        $first = $this->list('?view=customers')->json();
        $this->assertSame(12, $first['total']);
        $this->assertSame(2, $first['pages']);
        $this->assertCount(10, $first['groups']);
        $this->assertSame('Cust 12', $first['groups'][0]['name']); // the most usable first
        $this->assertSame(['Cust 2', 'Cust 1'], array_column($this->list('?view=customers&page=2')->json('groups'), 'name'));
    }

    public function test_an_opened_group_reads_one_customers_tickets_with_a_page_size(): void
    {
        foreach (range(1, 3) as $i) {
            $this->voucher('active', "{$i}0.00", 'Maria Santos', 'maria@example.com', sprintf('2026-12-%02d 09:00:00', $i), code: "M{$i}");
        }
        $this->voucher('active', '9.00', 'Jose Reyes', 'jose@example.com');
        $maria = $this->customerId('maria@example.com');

        $all = $this->list("?customers={$maria}&per=50")->json();
        $this->assertSame(['M3', 'M2', 'M1'], array_column($all['vouchers'], 'code'));
        $this->assertSame(3, $all['total']);

        $one = $this->list("?customers={$maria}&per=1")->json();
        $this->assertCount(1, $one['vouchers']);
        $this->assertSame(3, $one['total']);
        $this->assertSame(3, $one['pages']);
        $this->assertCount(1, $this->list("?customers={$maria}&per=0")->json('vouchers')); // never below 1
    }

    public function test_the_picker_lists_customers_with_vouchers_and_what_they_can_still_use(): void
    {
        $this->voucher('active', '100.00', 'Maria Santos', 'maria@example.com');
        $this->voucher('active', '50.00', 'Maria Santos', 'maria@example.com');
        $this->voucher('used', '30.00', 'Maria Santos', 'maria@example.com', order: 'CRS1');
        $this->voucher('used', '70.00', 'Ana Cruz', 'ana@example.com');
        $this->voucher('failed', '999.00', 'Never Seen', 'never@example.com');
        Customer::create(['email' => 'novoucher@example.com', 'name' => 'No Voucher']);

        $r = $this->picker()->json('customers');

        $this->assertSame(['Ana Cruz', 'Maria Santos'], array_column($r, 'name')); // by name; no vouchers, no row
        $this->assertSame(['usable' => '0.00', 'n' => 1], ['usable' => $r[0]['usable'], 'n' => $r[0]['n']]);
        $this->assertEquals(['id' => $this->customerId('maria@example.com'), 'name' => 'Maria Santos', 'email' => 'maria@example.com', 'n' => 3, 'usable' => '150.00'], $r[1]);

        $this->assertSame(['Maria Santos'], array_column($this->picker('?q=maria@')->json('customers'), 'name'));
        $this->assertSame(['Ana Cruz'], array_column($this->picker('?q=cruz')->json('customers'), 'name'));
        $this->assertSame([], $this->picker('?q=%25')->json('customers')); // % is plain text
    }

    public function test_the_picker_shows_at_most_thirty_customers(): void
    {
        foreach (range(1, 35) as $i) {
            $this->voucher('active', '1.00', sprintf('Cust %02d', $i), "p{$i}@example.com");
        }

        $r = $this->picker()->json('customers');

        $this->assertCount(30, $r);
        $this->assertSame('Cust 01', $r[0]['name']);
        $this->assertCount(1, $this->picker('?q=Cust 35')->json('customers'));
    }

    public function test_an_account_specialist_gets_only_their_own_customers_in_the_picker_and_the_groups(): void
    {
        $mine = $this->staff('account_specialist');
        $other = $this->staff('account_specialist');
        $this->voucher('active', '10.00', 'Mine Customer', 'mine@example.com', as: $mine);
        $this->voucher('active', '20.00', 'Other Customer', 'other@example.com', as: $other);

        $this->assertMaxQueries(2, function () use ($mine) {
            $this->assertSame(['Mine Customer'], array_column($this->acting($mine)->getJson('/api/vouchers/customers')->assertOk()->json('customers'), 'name'));
        });
        $this->assertMaxQueries(3, function () use ($mine) {
            $g = $this->acting($mine)->getJson('/api/vouchers?view=customers')->assertOk()->json();
            $this->assertSame(['Mine Customer'], array_column($g['groups'], 'name'));
            $this->assertSame(1, $g['total']);
        });
        // asking for another AS's customer by id returns nothing
        $this->assertSame(0, $this->acting($mine)->getJson('/api/vouchers?customers='.$this->customerId('other@example.com'))->assertOk()->json('total'));
        $this->assertCount(2, $this->picker()->json('customers')); // the admin sees both
    }

    public function test_the_picker_needs_vouchers_view(): void
    {
        $this->getJson('/api/vouchers/customers')->assertUnauthorized();

        $nobody = Role::forceCreate(['code' => 'plain', 'name' => 'Plain']);
        $user = User::factory()->create(['role_id' => $nobody->id]);
        $this->acting($user)->getJson('/api/vouchers/customers')->assertForbidden();
    }
}
