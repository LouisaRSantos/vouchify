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

/** The customer Home, the egg wallet (slice 32b): what it carries, what it leaves out, and the budget. */
class MyHomeTest extends TestCase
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

    private function req(Customer $c, array $over = []): VoucherRequest
    {
        $this->n++;

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-1-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "MADBDR000000{$this->n}", 'customer_dr' => "MADBDR000000{$this->n}", 'shopify_order_name' => 'CRS1',
            'dr_date' => '2026-12-18', 'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'), 'pcs_claimed' => 5,
            'source' => 'customer', 'stage' => 'filed', ...$over,
        ]));
    }

    private function voucher(Customer $c, array $v = [], array $r = []): int
    {
        $req = $this->req($c, ['stage' => ($v['status'] ?? 'active') === 'used' ? 'used' : 'issued', ...$r]);

        return DB::table('vouchers')->insertGetId(['request_id' => $req->id, 'customer_id' => $c->id, 'dr_no' => $req->dr_no, 'code' => 'MAD'.str_pad((string) $this->n, 6, '0', STR_PAD_LEFT), 'amount' => '120.00',
            'status' => 'active', 'issued_at' => now(), 'created_at' => now(), 'updated_at' => now(), ...$v]);
    }

    private function home(Customer $c)
    {
        return $this->assertMaxQueries(3, fn () => $this->acting($c)->getJson('/api/my/home')->assertOk());
    }

    public function test_the_shell_is_one_query_and_carries_no_data(): void
    {
        $c = $this->customer();
        $this->voucher($c, ['code' => 'SECRET001']);

        $this->assertMaxQueries(1, fn () => $this->acting($c)->get('/home')->assertOk()->assertSee('customerHome', false)->assertDontSee('SECRET001')->assertDontSee('MARIA SANTOS'));
    }

    public function test_the_page_carries_the_reveal_dialog_and_the_egg_pictures_exist(): void
    {
        $c = $this->customer();

        // the dialog is an empty shell (reveal.js fills it); the hero eggs are plain pictures, so the page needs no 3D
        $this->acting($c)->get('/home')->assertOk()->assertSee('id="reveal"', false)->assertSee('data-three=', false)->assertSee('img/egg-cracked.webp', false);

        foreach (['cracked', 'whole', 'empty'] as $egg) {
            $this->assertFileExists(public_path("img/egg-{$egg}.webp"));
        }
        $this->assertFileExists(public_path('vendor/three-r128/three.min.js'));
    }

    public function test_the_shell_keeps_the_crack_and_carries_the_activity_pop_up(): void
    {
        $c = $this->customer();
        $this->req($c, ['stage' => 'returned', 'ticket_no' => 'RTV-SECRET-9', 'remarks' => 'Blurry photo']);

        $page = $this->assertMaxQueries(1, fn () => $this->acting($c)->get('/home')->assertOk());

        // slice 32d moved the egg, not its wiring: the tap, the hover tick-tock and the reveal dialog are still there
        $page->assertSee('@click="$store.reveal.open(ready)"', false)
            ->assertSee('@mouseenter="$store.reveal.hover($el)"', false)
            ->assertSee('@mouseleave="$store.reveal.unhover()"', false)
            ->assertSee('<dialog class="reveal"', false)
            // the chips, the glass pop-up, the phone sections and the steps are shells too: no ticket, no remarks in the page
            ->assertSee('<dialog class="act"', false)
            ->assertSee('class="chips"', false)
            ->assertSee('class="band acts"', false)
            ->assertSee('How your egg fills up')
            ->assertDontSee('RTV-SECRET-9')
            ->assertDontSee('Blurry photo');
    }

    public function test_the_hero_has_four_states_worth_of_data(): void
    {
        // nothing at all
        $r = $this->home($this->customer('none@example.com'));
        $r->assertJsonPath('wallet.ready.n', 0)->assertJsonPath('wallet.used.n', 0)->assertJsonPath('progress', [])->assertJsonPath('used', []);

        // one request waiting
        $c = $this->customer();
        $w = $this->req($c, ['stage' => 'endorsed']);
        $r = $this->home($c);
        $r->assertJsonPath('wallet.ready.n', 0)->assertJsonPath('progress.0.id', $w->id)->assertJsonPath('progress.0.line', 'Logistics is setting the amount');

        // only used vouchers
        $d = $this->customer('used@example.com');
        $this->voucher($d, ['status' => 'used', 'used_at' => now(), 'used_order_name' => '#1001']);
        $this->home($d)->assertJsonPath('wallet.used', ['n' => 1, 'amt' => '120.00'])->assertJsonPath('used.0.order', '#1001')->assertJsonPath('progress', []);

        // ready vouchers
        $e = $this->customer('ready@example.com');
        $this->voucher($e, ['amount' => '120.10']);
        $this->voucher($e, ['amount' => '0.20']);
        $this->home($e)->assertJsonPath('wallet.ready', ['n' => 2, 'amt' => '120.30']);
    }

    public function test_requests_in_progress_are_open_ones_only_returned_first_and_only_their_own(): void
    {
        $me = $this->customer();
        $other = $this->customer('other@example.com');
        $filed = $this->req($me);
        $returned = $this->req($me, ['stage' => 'returned', 'remarks' => 'Photo is blurry']);
        $approved = $this->req($me, ['stage' => 'approved']);
        $this->req($me, ['stage' => 'issued']);
        $this->req($me, ['stage' => 'used']);
        $this->req($me, ['stage' => 'rejected']);
        $this->req($me, ['stage' => 'covered']);
        $this->req($me, ['source' => 'import']);
        $this->req($me)->delete();
        $this->req($other);

        $r = $this->home($me);

        $this->assertSame([$returned->id, $approved->id, $filed->id], array_column($r->json('progress'), 'id'));
        $r->assertJsonPath('progress.0.line', 'Needs a fix from you')->assertJsonPath('progress.0.remarks', 'Photo is blurry')->assertJsonPath('progress.1.line', 'Approved. Your voucher is being made');
    }

    public function test_at_most_ten_open_requests_and_the_latest_five_used_vouchers_are_listed(): void
    {
        $c = $this->customer();
        foreach (range(1, 12) as $i) {
            $this->req($c);
        }
        foreach (range(1, 7) as $i) {
            $this->voucher($c, ['status' => 'used', 'used_at' => now()->subDays($i)]);
        }

        $r = $this->home($c);

        $r->assertJsonCount(10, 'progress')->assertJsonCount(5, 'used')->assertJsonPath('wallet.used.n', 7);
        $times = array_column($r->json('used'), 'used_at');
        $this->assertSame($times, collect($times)->sortDesc()->values()->all());
    }

    public function test_the_wallet_counts_old_sheet_vouchers_but_not_pending_failed_other_customers_or_deleted_requests(): void
    {
        $me = $this->customer();
        $other = $this->customer('other@example.com');
        $this->voucher($me);
        $this->voucher($me, [], ['source' => 'import']);
        $this->voucher($me, ['status' => 'pending']);
        $this->voucher($me, ['status' => 'failed']);
        $this->voucher($other);
        $this->voucher($me);
        VoucherRequest::query()->latest('id')->first()->delete();

        $this->home($me)->assertJsonPath('wallet.ready', ['n' => 2, 'amt' => '240.00']);
    }

    public function test_the_json_carries_nothing_a_customer_may_not_see(): void
    {
        $c = $this->customer();
        $this->req($c, ['stage' => 'endorsed', 'remarks' => 'staff only note', 'erp_status' => 'ok', 'amount_computed' => '999.00']);
        $this->voucher($c, ['shopify_discount_id' => 'gid://shopify/DiscountCodeNode/1', 'status' => 'used', 'used_at' => now()]);

        $body = $this->home($c)->getContent();

        $this->assertStringNotContainsString('gid://', $body);
        $this->assertStringNotContainsString('staff only note', $body);
        $this->assertStringNotContainsString('999.00', $body);
        $this->assertDoesNotMatchRegularExpression('/bos|erp|approv|endorser/i', str_replace('Approved. Your voucher is being made', '', $body));
    }

    public function test_a_part_the_customer_role_may_not_see_is_left_out_and_costs_no_query(): void
    {
        $c = $this->customer();
        $this->req($c);
        $this->voucher($c);
        $perm = fn (string $code) => DB::table('permissions')->where('code', $code)->pluck('id');

        DB::table('role_permissions')->where('role_id', Role::customerId())->whereIn('permission_id', $perm('vouchers.view'))->delete();
        Role::forgetCache();
        CacheWarmer::run();
        $r = $this->assertMaxQueries(2, fn () => $this->acting($c)->getJson('/api/my/home')->assertOk());
        $r->assertJsonPath('can', ['requests' => true, 'vouchers' => false])->assertJsonPath('wallet', null)->assertJsonPath('used', [])->assertJsonCount(1, 'progress');

        DB::table('role_permissions')->where('role_id', Role::customerId())->whereIn('permission_id', $perm('requests.view'))->delete();
        Role::forgetCache();
        CacheWarmer::run();
        $r = $this->assertMaxQueries(1, fn () => $this->acting($c)->getJson('/api/my/home')->assertOk());
        $r->assertJsonPath('can', ['requests' => false, 'vouchers' => false])->assertJsonPath('progress', []);
    }

    public function test_staff_and_customers_cannot_use_each_others_routes(): void
    {
        $c = $this->customer();
        $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

        $this->actingAs($admin)->getJson('/api/my/home')->assertUnauthorized();
        app('auth')->forgetGuards();
        $this->flushSession();
        $this->getJson('/api/my/home')->assertUnauthorized();
    }

    public function test_after_a_cache_clear_the_warm_up_keeps_the_routes_within_budget(): void
    {
        $c = $this->customer();
        $this->req($c);
        $this->voucher($c, ['status' => 'used', 'used_at' => now()]);
        Cache::flush();
        CacheWarmer::run();

        $this->home($c);
        $this->assertMaxQueries(1, fn () => $this->acting($c)->get('/home')->assertOk());
    }
}
