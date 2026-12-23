<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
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

/** The tester account's customer preview (docs/rules.md, Customer preview): another customer's orders, vouchers and requests, read only. */
class CustomerPreviewTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Customer $tester;

    private Customer $real;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class]);
        Cache::flush();
        CacheWarmer::run();

        $this->tester = $this->customer('systembfpartner@bvapcloud.com', 'S-TESTER', 'TESTER');
        $this->real = $this->customer('gabriel@example.com', 'S-REAL', 'GABRIEL CABE');
        $this->setting('preview_on', true);
        $this->setting('preview_customer', 'gabriel@example.com');

        foreach ([['CRS1', 'S-TESTER'], ['CRS2', 'S-REAL'], ['CRS3', 'S-REAL']] as [$name, $who]) {
            DB::table('orders')->insert(['shopify_order_id' => (string) ++$this->n, 'name' => $name, 'shopify_customer_id' => $who, 'placed_at' => now(),
                'financial_status' => 'PAID', 'fulfillment_status' => 'FULFILLED', 'fulfilled_at' => now(), 'subtotal' => '100.00', 'discounts' => '0.00',
                'total' => '100.00', 'items' => '[]', 'shopify_updated_at' => now(), 'synced_at' => now()]);
        }
    }

    private function customer(string $email, string $shopify, string $name): Customer
    {
        $c = new Customer;
        $c->forceFill(['email' => $email, 'name' => $name, 'shopify_customer_id' => $shopify, 'is_active' => true, 'password' => 'secret-pass-1'])->save();

        return $c;
    }

    private function acting(Customer $c): static
    {
        app('auth')->forgetGuards();

        return $this->withSession(['login_customer_'.sha1(SessionGuard::class) => $c->id]);
    }

    private function setting(string $key, mixed $value): void
    {
        DB::table('settings')->upsert([['key' => $key, 'value' => json_encode($value), 'updated_at' => now()]], ['key'], ['value']);
        SettingRules::put($key, $value);
    }

    private function request(Customer $c, string $stage = 'filed'): VoucherRequest
    {
        $this->n++;

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "DR{$this->n}", 'customer_dr' => "DR{$this->n}", 'shopify_order_name' => 'CRS2',
            'dr_date' => '2026-12-18', 'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'), 'pcs_claimed' => 5,
            'source' => 'customer', 'stage' => $stage, 'remarks' => $stage === 'returned' ? 'Send a clearer photo' : null,
        ]));
    }

    private function switchOn(): void
    {
        $this->assertMaxQueries(3, fn () => $this->acting($this->tester)->postJson('/api/my/preview', ['on' => true])->assertOk()->assertJson(['on' => true, 'name' => 'GABRIEL CABE']));
    }

    private function orderNames(): array
    {
        return array_column($this->assertMaxQueries(2, fn () => $this->acting($this->tester)->getJson('/api/my/orders')->assertOk())->json('orders'), 'name');
    }

    public function test_off_shows_the_testers_own_on_shows_the_other_customers_and_off_again_goes_back(): void
    {
        $this->assertSame(['CRS1'], $this->orderNames());
        $this->assertMaxQueries(1, fn () => $this->acting($this->tester)->getJson('/api/me'))->assertJsonPath('preview', ['on' => false, 'name' => null, 'email' => 'gabriel@example.com']);

        $this->switchOn();
        $this->assertEqualsCanonicalizing(['CRS2', 'CRS3'], $this->orderNames());
        $this->acting($this->tester)->getJson('/api/my/orders')->assertJsonPath('orders.0.can_report', false); // never as that customer
        $this->acting($this->tester)->getJson('/api/me')->assertJsonPath('preview.on', true)->assertJsonPath('preview.name', 'GABRIEL CABE');

        $this->assertMaxQueries(2, fn () => $this->acting($this->tester)->postJson('/api/my/preview', ['on' => false])->assertOk());
        $this->assertSame(['CRS1'], $this->orderNames());

        $this->assertSame(['customer.preview_on', 'customer.preview_off'], ActivityLog::whereIn('action', ['customer.preview_on', 'customer.preview_off'])->orderBy('id')->pluck('action')->all());
    }

    public function test_vouchers_and_requests_follow_the_switch_and_fix_is_never_offered(): void
    {
        $mine = $this->request($this->tester);
        $theirs = $this->request($this->real, 'returned');
        DB::table('vouchers')->insert(['request_id' => $theirs->id, 'customer_id' => $this->real->id, 'dr_no' => $theirs->dr_no, 'code' => 'MAD000777', 'amount' => '120.00', 'status' => 'active', 'issued_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->switchOn();

        $v = $this->assertMaxQueries(3, fn () => $this->acting($this->tester)->getJson('/api/my/vouchers')->assertOk());
        $this->assertSame(['MAD000777'], array_column($v->json('ready.items') ?? $v->json('ready'), 'code'));
        $list = $this->assertMaxQueries(3, fn () => $this->acting($this->tester)->getJson('/api/my/requests')->assertOk());
        $this->assertSame([$theirs->id], array_column($list->json('items'), 'id'));
        $this->assertMaxQueries(3, fn () => $this->acting($this->tester)->getJson("/api/my/requests/{$theirs->id}"))->assertOk()
            ->assertJsonPath('request.actions', [])->assertJsonPath('request.email', 'gabriel@example.com');
        $this->acting($this->tester)->getJson("/api/my/requests/{$mine->id}")->assertNotFound(); // the tester's own are hidden while previewing
        $home = $this->assertMaxQueries(3, fn () => $this->acting($this->tester)->getJson('/api/my/home')->assertOk());
        $this->assertSame([$theirs->id], array_column($home->json('progress'), 'id'));
        $this->assertSame('120.00', $home->json('wallet.ready.amt'));

        // a write still acts as the tester: the fix of the other customer's returned request is refused, and nothing changes
        $this->acting($this->tester)->postJson("/api/my/requests/{$theirs->id}/fix", ['dr_no' => 'DR9', 'order_reference' => 'CRS2', 'dr_date' => '2026-12-18', 'issue_type_id' => $theirs->issue_type_id, 'pcs_claimed' => 6])->assertStatus(422);
        $this->assertSame('returned', $theirs->fresh()->stage);
    }

    public function test_only_the_tester_and_only_while_an_admin_has_it_on(): void
    {
        $this->acting($this->real)->postJson('/api/my/preview', ['on' => true])->assertForbidden(); // another customer
        $this->acting($this->real)->getJson('/api/me')->assertJsonPath('preview', null);

        $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
        app('auth')->forgetGuards();
        $this->flushSession()->withSession(['login_web_'.sha1(SessionGuard::class) => $admin->id])->postJson('/api/my/preview', ['on' => true])->assertUnauthorized(); // staff

        $this->setting('preview_on', false);
        $this->acting($this->tester)->postJson('/api/my/preview', ['on' => true])->assertForbidden();
        $this->acting($this->tester)->getJson('/api/me')->assertJsonPath('preview', null);
    }

    public function test_an_unknown_or_unlinked_preview_customer_is_refused(): void
    {
        $this->setting('preview_customer', 'nobody@example.com');
        $this->acting($this->tester)->postJson('/api/my/preview', ['on' => true])->assertStatus(422)->assertJsonPath('message', 'Settings: that preview customer was not found.');

        $this->customer('noshopify@example.com', 'X', 'NO SHOPIFY')->forceFill(['shopify_customer_id' => null])->save();
        $this->setting('preview_customer', 'noshopify@example.com');
        $this->acting($this->tester)->postJson('/api/my/preview', ['on' => true])->assertStatus(422);
        $this->assertSame(0, ActivityLog::where('action', 'customer.preview_on')->count());
    }

    public function test_turning_it_off_or_repairing_in_settings_drops_the_preview_on_the_next_page(): void
    {
        $this->switchOn();
        $this->setting('preview_customer', 'someone-else@example.com');
        $this->assertSame(['CRS1'], $this->orderNames());

        $this->setting('preview_customer', 'gabriel@example.com');
        $this->switchOn();
        $this->setting('preview_on', false);
        $this->assertSame(['CRS1'], $this->orderNames());
    }

    public function test_a_cold_settings_cache_asks_for_a_reload_instead_of_a_fourth_query(): void
    {
        SettingRules::forget();

        $this->acting($this->tester)->postJson('/api/my/preview', ['on' => true])->assertStatus(409)->assertJsonPath('reload', true);
    }

    public function test_the_settings_take_an_email_or_nothing(): void
    {
        $this->assertSame(['a@b.ph', '', null, null], array_map(fn ($v) => SettingRules::clean('preview_customer', $v), ['A@B.PH', '', 'not an email', str_repeat('a', 190).'@b.ph']));
        $this->assertSame([true, false], [SettingRules::clean('preview_on', 'on'), SettingRules::clean('preview_on', 'off')]);
    }
}
