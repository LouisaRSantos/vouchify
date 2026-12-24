<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\IssueType;
use App\Models\Role;
use App\Models\User;
use App\Models\VoucherRequest;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** The list behind the Requests screen: chips with counts, stage filter, sorting and 10 a page (GET /api/requests). */
class RequestListTest extends TestCase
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

    private function as(string $role, string $name = 'Staff'): static
    {
        $user = User::factory()->create(['name' => $name, 'role_id' => Role::where('code', $role)->value('id')]);
        Role::cached($user->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function make(string $stage = 'filed', array $over = [], string $customer = 'Maria Santos'): VoucherRequest
    {
        $this->n++;
        $c = Customer::firstOrCreate(['email' => str_replace(' ', '.', strtolower($customer)).'@example.com'], ['name' => $customer]);

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-{$this->n}-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "DR{$this->n}", 'customer_dr' => "DR{$this->n}",
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-18', 'issue_type_id' => IssueType::where('code', 'wrong_sku_delivered')->value('id'),
            'pcs_claimed' => 5, 'source' => 'customer', 'stage' => $stage, ...$over,
        ]));
    }

    private function list(string $query = '', string $role = 'admin')
    {
        $user = $this->as($role);

        return $this->assertMaxQueries(3, fn () => $user->getJson('/api/requests'.$query)->assertOk());
    }

    public function test_the_chips_count_every_stage_and_closed_only_counts_in_all(): void
    {
        foreach (['filed', 'filed', 'endorsed', 'approved', 'returned', 'issued', 'used', 'rejected', 'covered'] as $stage) {
            $this->make($stage);
        }

        $counts = $this->list()->json('counts');

        $this->assertSame(
            ['review' => 2, 'logistics' => 1, 'returned' => 1, 'issued' => 1, 'used' => 1, 'closed' => 2, 'all' => 9, 'auto' => 0, 'stuck' => 1, 'me' => 3],
            $counts,
        );
    }

    public function test_a_stage_chip_filters_and_the_total_follows_it(): void
    {
        foreach (['filed', 'endorsed', 'approved', 'issued', 'used'] as $stage) {
            $this->make($stage, ['endorsed_at' => now()]);
        }

        $logistics = $this->list('?stage=logistics');
        $this->assertSame(['approved', 'endorsed', 'filed', 'issued', 'used'], collect($logistics->json('items'))->pluck('stage')->sort()->values()->all());
        $logistics->assertJsonPath('total', 5)->assertJsonPath('counts.logistics', 1)->assertJsonPath('counts.all', 5);

        $this->list('?stage=used')->assertJsonPath('total', 1)->assertJsonPath('items.0.status', 'Used');
        $this->list('?stage=nonsense')->assertJsonPath('total', 5); // an unknown chip is All
    }

    public function test_the_logistics_tab_lists_every_endorsed_request_pending_first_with_the_decision(): void
    {
        $sentBack = $this->make('filed', ['endorsed_at' => now()->subDays(3)]);
        $approved = $this->make('issued', ['endorsed_at' => now()->subDays(2), 'amount_approved' => '10.00']);
        $pending = $this->make('endorsed', ['endorsed_at' => now()->subDay()]);
        $backAndReturned = $this->make('returned', ['endorsed_at' => now()->subDays(4)]);
        $this->make('filed');                                        // never endorsed
        $this->make('rejected', ['endorsed_at' => now()]);           // closed
        $this->make('covered', ['endorsed_at' => now()]);

        $tab = $this->list('?stage=logistics');
        $items = collect($tab->json('items'));

        $this->assertSame($pending->id, $items[0]['id']);            // Pending first, then newest
        $this->assertEquals(
            [$pending->id => 'pending', $approved->id => 'approved', $backAndReturned->id => 'sent_back', $sentBack->id => 'sent_back'],
            $items->pluck('logistics', 'id')->all(),
        );
        $tab->assertJsonPath('total', 4)->assertJsonPath('counts.logistics', 1)->assertJsonPath('counts.all', 7);

        // the other tabs carry the field too, empty for a request that never reached Logistics
        $review = collect($this->list('?stage=review')->json('items'))->firstWhere('stage', 'filed');
        $this->assertTrue(array_key_exists('logistics', $review) && $review['logistics'] === null);
    }

    public function test_the_logistics_tab_follows_the_search_the_sort_and_the_scope(): void
    {
        $paolo = User::factory()->create(['role_id' => Role::where('code', 'account_specialist')->value('id')]);
        $mine = $this->make('issued', ['endorsed_at' => now(), 'account_specialist_id' => $paolo->id], 'Zed Zulu');
        $this->make('issued', ['endorsed_at' => now()], 'Amy Abad');

        $this->list('?stage=logistics&q=Zulu')->assertJsonPath('total', 1)->assertJsonPath('counts.logistics', 0);
        $this->assertSame('Amy Abad', $this->list('?stage=logistics&sort=name&dir=asc')->json('items.0.customer'));

        Role::cached($paolo->role_id);
        app('auth')->forgetGuards();
        $own = $this->assertMaxQueries(3, fn () => $this->withSession(['login_web_'.sha1(SessionGuard::class) => $paolo->id])->getJson('/api/requests?stage=logistics')->assertOk());
        $own->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $mine->id)->assertJsonPath('items.0.logistics', 'approved');
    }

    public function test_auto_validated_has_its_own_filter_and_the_row_says_so(): void
    {
        $this->make('filed', ['auto_validated' => true]);
        $this->make('filed');

        $auto = $this->list('?stage=auto');

        $auto->assertJsonPath('total', 1)->assertJsonPath('items.0.auto', true)->assertJsonPath('counts.auto', 1);
    }

    public function test_no_voucher_lists_the_approved_requests_that_still_have_none(): void
    {
        $stuck = $this->make('approved');
        $this->make('approved', customer: 'Jose Cruz');
        $this->make('approved', ['source' => 'import', 'customer_dr' => null]); // the old sheet's: it never gets one here
        $this->make('issued');

        $all = $this->list('?stage=stuck')->assertJsonPath('total', 2)->assertJsonPath('counts.stuck', 2);
        $this->assertCount(2, $all->json('items'));
        $found = $this->list('?stage=stuck&q=maria')->assertJsonPath('total', 1)->assertJsonPath('counts.stuck', 2);
        $this->assertSame([$stuck->id], array_column($found->json('items'), 'id'));
        $this->list('?stage=stuck', 'account_specialist')->assertJsonPath('total', 0)->assertJsonPath('counts.stuck', 0); // not theirs
    }

    public function test_search_narrows_the_total_but_not_the_chip_counts(): void
    {
        $this->make('filed', [], 'Maria Santos');
        $this->make('endorsed', [], 'Juan Reyes');
        $this->make('filed', [], 'Juan Reyes');

        $found = $this->list('?q=juan');

        $found->assertJsonPath('total', 2)->assertJsonPath('counts.all', 3)->assertJsonPath('counts.review', 2);
        $this->list('?q=juan&stage=review')->assertJsonPath('total', 1);
    }

    public function test_ten_a_page_with_the_page_clamped_into_range(): void
    {
        foreach (range(1, 23) as $i) {
            $this->make();
        }

        $this->list('?page=3')->assertJsonCount(3, 'items')->assertJsonPath('page', 3)->assertJsonPath('pages', 3)->assertJsonPath('total', 23);
        $this->list('?page=99')->assertJsonPath('page', 3);
        $this->list('?page=-4')->assertJsonPath('page', 1);
    }

    public function test_it_sorts_by_name_amount_and_stage_and_ties_go_newest_first(): void
    {
        $a = $this->make('endorsed', ['amount_approved' => '90.00'], 'Zed Zane');
        $b = $this->make('filed', ['amount_approved' => '99.50'], 'Ana Abad');
        $c = $this->make('issued', [], 'Ana Abad');

        $names = fn (string $q) => collect($this->list($q)->json('items'))->pluck('id')->all();

        $this->assertSame([$c->id, $b->id, $a->id], $names('?sort=name&dir=asc'));
        $this->assertSame([$a->id, $c->id, $b->id], $names('?sort=name&dir=desc'));
        $this->assertSame([$c->id, $a->id, $b->id], $names('?sort=amt&dir=asc')); // not set counts as 0
        $this->assertSame([$b->id, $a->id, $c->id], $names('?sort=stage&dir=asc'));
        $this->assertSame([$c->id, $b->id, $a->id], $names('')); // default: newest first
    }

    public function test_it_sorts_by_the_issue_name(): void
    {
        $breakages = $this->make();
        $others = $this->make('filed', ['issue_type_id' => IssueType::where('code', 'others')->value('id')]);

        $first = fn (string $dir) => $this->list("?sort=issue&dir={$dir}")->json('items.0.id');

        $this->assertSame($others->id, $first('asc')); // Others before Wrong SKU delivered
        $this->assertSame($breakages->id, $first('desc'));
    }

    public function test_the_amount_comes_back_as_a_string_and_null_while_not_set(): void
    {
        $this->make('issued', ['amount_approved' => '1234.50']);
        $this->make();

        $items = $this->list('?sort=amt&dir=desc')->json('items');

        $this->assertSame(['1234.50', null], [$items[0]['amount'], $items[1]['amount']]);
    }

    public function test_an_account_specialist_gets_counts_for_their_own_requests_only(): void
    {
        $paolo = User::factory()->create(['role_id' => Role::where('code', 'account_specialist')->value('id')]);
        $this->make('filed', ['account_specialist_id' => $paolo->id]);
        $this->make('endorsed');
        $this->make('filed');

        Role::cached($paolo->role_id);
        app('auth')->forgetGuards();
        $res = $this->assertMaxQueries(3, fn () => $this->withSession(['login_web_'.sha1(SessionGuard::class) => $paolo->id])->getJson('/api/requests')->assertOk());

        $res->assertJsonPath('total', 1)->assertJsonPath('counts.all', 1)->assertJsonPath('counts.logistics', 0);
    }
}
