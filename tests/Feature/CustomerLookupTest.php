<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\IssueType;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** The customer picker on the filing form (slice 4e): GET /api/requests/customers?q=. */
class CustomerLookupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class]);
        IssueType::cached();
    }

    private function as(string $role): static
    {
        $user = User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
        Role::cached($user->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function customer(string $name, ?string $email = null, ?string $store = null): Customer
    {
        return Customer::forceCreate(['name' => $name, 'email' => $email ?? strtolower(str_replace(' ', '.', $name)).'@example.com', 'store_code' => $store]);
    }

    private function find(string $q, string $role = 'account_specialist', int $queries = 2)
    {
        $client = $this->as($role); // the role cache is warmed here, outside the count

        return $this->assertMaxQueries($queries, fn () => $client->getJson('/api/requests/customers?q='.urlencode($q))->assertOk());
    }

    public function test_it_matches_name_email_or_store_code_and_ignores_case(): void
    {
        $this->customer('Maria Santos', 'maria@shop.example', 'MAD004902');
        $this->customer('Pedro Reyes', 'pedro@reyes.example');

        $byName = $this->find('SANTOS');
        $byName->assertJsonCount(1, 'items')->assertJsonPath('items.0.name', 'Maria Santos')->assertJsonPath('items.0.email', 'maria@shop.example')->assertJsonPath('items.0.store_code', 'MAD004902');
        $this->find('reyes.example')->assertJsonPath('items.0.name', 'Pedro Reyes');
        $this->find('mad0049')->assertJsonPath('items.0.name', 'Maria Santos');
        $this->find('nobody here')->assertJsonCount(0, 'items');
    }

    public function test_it_answers_with_the_id_only_the_fields_the_picker_needs(): void
    {
        $c = $this->customer('Maria Santos');

        $item = $this->find('maria')->json('items.0');

        $this->assertSame(['id', 'name', 'email', 'store_code'], array_keys($item));
        $this->assertSame($c->id, $item['id']);
    }

    public function test_it_returns_at_most_eight_by_name(): void
    {
        foreach (range(1, 12) as $i) {
            $this->customer(sprintf('Cruz %02d', 13 - $i)); // made in reverse order
        }

        $items = $this->find('cruz')->json('items');

        $this->assertCount(8, $items);
        $this->assertSame(['Cruz 01', 'Cruz 02', 'Cruz 03', 'Cruz 04', 'Cruz 05', 'Cruz 06', 'Cruz 07', 'Cruz 08'], array_column($items, 'name'));
    }

    public function test_the_best_match_comes_first(): void
    {
        $this->customer('Alcris Jacob', 'aljacob@example.com');           // a word in the name starts with "ja"
        $this->customer('Ajay Sari Sari', 'ajay@example.com');            // "ja" only inside the name
        $this->customer('Bert Uy', 'jaff@example.com');                    // the email starts with "ja"
        $this->customer('Jasmin Cruz', 'cruz@example.com');               // the name starts with "ja"

        $this->assertSame(['Jasmin Cruz', 'Alcris Jacob', 'Bert Uy', 'Ajay Sari Sari'], array_column($this->find('ja')->json('items'), 'name'));
    }

    public function test_less_than_two_characters_is_an_empty_list_with_no_search(): void
    {
        $this->customer('Maria Santos');

        $this->find('m', queries: 1)->assertJsonCount(0, 'items');
        $this->find('  ', queries: 1)->assertJsonCount(0, 'items');
        $this->find('', queries: 1)->assertJsonCount(0, 'items');
    }

    public function test_percent_and_underscore_are_taken_literally(): void
    {
        $this->customer('Rose 100% Eggs', 'rose@example.com');
        $this->customer('Rose Garden', 'garden@example.com');
        $this->customer('Ann_Lee', 'ann@example.com');
        $this->customer('Annie Lee', 'annie@example.com');

        $this->find('100%')->assertJsonCount(1, 'items')->assertJsonPath('items.0.name', 'Rose 100% Eggs');
        $this->find('n_l')->assertJsonCount(1, 'items')->assertJsonPath('items.0.name', 'Ann_Lee'); // not "Annie Lee"
        $this->find('!')->assertJsonCount(0, 'items');
    }

    public function test_an_account_specialist_can_use_it_without_customers_view_and_a_guest_or_viewer_cannot(): void
    {
        $this->customer('Maria Santos');
        $this->find('maria', 'account_specialist')->assertJsonCount(1, 'items'); // the AS has requests.add, not customers.view
        $this->find('maria', 'admin')->assertJsonCount(1, 'items');

        $role = Role::create(['code' => 'viewer', 'name' => 'Viewer', 'is_system' => false]);
        $viewer = User::factory()->create(['role_id' => $role->id]);
        Role::cached($role->id);
        app('auth')->forgetGuards();
        $this->withSession(['login_web_'.sha1(SessionGuard::class) => $viewer->id])->getJson('/api/requests/customers?q=maria')->assertForbidden();
    }

    public function test_a_guest_is_refused(): void
    {
        $this->getJson('/api/requests/customers?q=maria')->assertUnauthorized();
    }

    public function test_the_filing_form_shell_still_costs_one_query(): void
    {
        $client = $this->as('account_specialist');

        $this->assertMaxQueries(1, fn () => $client->get('/requests/new')->assertOk());
    }
}
