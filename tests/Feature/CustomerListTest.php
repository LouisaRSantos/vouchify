<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** The list behind the Customers screen: search, sort, 25 a page (GET /api/customers). */
class CustomerListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function as(string $role): static
    {
        $user = User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
        Role::cached($user->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function make(string $name, ?string $store = null, ?string $id = null, ?string $synced = null): Customer
    {
        return Customer::forceCreate(['name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@example.com',
            'store_code' => $store, 'shopify_customer_id' => $id, 'synced_at' => $synced]);
    }

    private function list(string $query = '')
    {
        $user = $this->as('admin');

        return $this->assertMaxQueries(3, fn () => $user->getJson('/api/customers'.$query)->assertOk());
    }

    public function test_lists_customers_by_name_with_the_shopify_id_as_text(): void
    {
        $this->make('Zed Cruz', 'CRS-L2', '9929405431999');
        $this->make('Ana Reyes', 'CRS-L1');

        $r = $this->list();

        $r->assertJsonPath('items.0.name', 'Ana Reyes')->assertJsonPath('items.0.shopify_id', null)
            ->assertJsonPath('items.1.shopify_id', '9929405431999')->assertJsonPath('items.1.store_code', 'CRS-L2')
            ->assertJsonPath('total', 2)->assertJsonPath('all', 2);
        $this->assertSame('9929405431999', $r->json('items.1.shopify_id')); // a string, never a number
    }

    public function test_search_finds_by_name_email_store_code_and_id_and_all_stays_the_full_count(): void
    {
        $this->make('Ana Reyes', 'CRS-L1', '111');
        $this->make('Juan Cruz', 'MAD-0167', '222');
        $this->make('Pedro Lim', null, '333');

        $this->list('?q=juan')->assertJsonPath('total', 1)->assertJsonPath('all', 3);
        $this->list('?q=ana.reyes@')->assertJsonPath('total', 1);
        $this->list('?q=MAD-01')->assertJsonPath('items.0.name', 'Juan Cruz');
        $this->list('?q=333')->assertJsonPath('items.0.name', 'Pedro Lim');
        $this->list('?q=%25')->assertJsonPath('total', 0); // a % is text, not a wildcard
    }

    public function test_sorts_by_store_code_with_empty_ones_last_and_by_id_as_a_number(): void
    {
        $this->make('A', 'B-2', '9');
        $this->make('B', null, '100');
        $this->make('C', 'A-1', '20');

        $this->assertSame(['C', 'A', 'B'], collect($this->list('?sort=store')->json('items'))->pluck('name')->all());
        $this->assertSame(['A', 'C', 'B'], collect($this->list('?sort=id')->json('items'))->pluck('name')->all()); // 9, 20, 100
        $this->assertSame(['B', 'C', 'A'], collect($this->list('?sort=id&dir=desc')->json('items'))->pluck('name')->all());
        $this->assertSame(['C', 'B', 'A'], collect($this->list('?dir=desc')->json('items'))->pluck('name')->all());
    }

    public function test_pages_of_25_and_a_page_past_the_end_is_the_last_one(): void
    {
        foreach (range(1, 30) as $i) {
            $this->make(sprintf('Cust %02d', $i));
        }

        $this->list()->assertJsonCount(25, 'items')->assertJsonPath('pages', 2)->assertJsonPath('total', 30);
        $this->list('?page=2')->assertJsonCount(5, 'items')->assertJsonPath('page', 2);
        $this->list('?page=99')->assertJsonPath('page', 2)->assertJsonCount(5, 'items');
    }

    public function test_reports_the_newest_sync_time(): void
    {
        $this->make('Ana', synced: '2026-12-21 02:00:00');
        $this->make('Ben', synced: '2026-12-20 02:00:00');

        $this->assertStringStartsWith('2026-12-21T02:00:00', $this->list()->json('synced'));
    }

    public function test_an_empty_list_is_a_normal_answer(): void
    {
        $this->list()->assertJsonPath('items', [])->assertJsonPath('total', 0)->assertJsonPath('synced', null)->assertJsonPath('pages', 1);
    }

    public function test_only_customers_manage_may_see_it(): void
    {
        $this->as('account_specialist')->getJson('/api/customers')->assertForbidden();
        $this->as('account_specialist')->get('/customers')->assertForbidden();
        $this->as('admin')->get('/customers')->assertOk()->assertSee('x-data="custs"', false);
    }

    public function test_a_signed_out_visitor_gets_a_401(): void
    {
        $this->getJson('/api/customers')->assertUnauthorized();
    }

    public function test_the_page_is_a_shell_with_no_customer_data_and_one_query(): void
    {
        $this->make('Ana Reyes');
        $user = $this->as('admin');

        $html = $this->assertMaxQueries(1, fn () => $user->get('/customers')->assertOk()->getContent());

        $this->assertStringNotContainsString('Ana Reyes', $html);
    }

    public function test_the_nav_shows_the_page_to_admin(): void
    {
        $this->as('admin')->getJson('/api/me')->assertOk()->assertJsonFragment(['key' => 'customers']);
    }
}
