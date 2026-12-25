<?php

namespace Tests\Feature;

use App\Jobs\SyncItems;
use App\Models\Customer;
use App\Models\IssueType;
use App\Models\Item;
use App\Models\RequestLine;
use App\Models\Role;
use App\Models\SyncRun;
use App\Models\User;
use App\Models\VoucherRequest;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** The Items screen (slice 19b): the shell and GET /api/items. Read only: there is no write route to test. */
class ItemListTest extends TestCase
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

    private function as(string $role): static
    {
        $user = User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
        Role::cached($user->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function item(string $code, string $name, ?string $type = 'White', ?string $unit = 'TRA', string $per = '30', ?string $synced = null): Item
    {
        return Item::forceCreate(['code' => $code, 'name' => $name, 'type' => $type, 'unit' => $unit, 'pcs_per_unit' => $per, 'synced_at' => $synced]);
    }

    /** A request with one BOS line (item, pieces, amount) in a stage. */
    private function claim(string $item, int $pcs, string $amount, string $stage = 'issued', string $at = '2026-12-10 09:00:00', ?string $deleted = null): VoucherRequest
    {
        $this->n++;
        $c = Customer::firstOrCreate(['email' => "c{$this->n}@example.com"], ['name' => "Customer {$this->n}"]);
        $r = VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-{$this->n}-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "DR{$this->n}", 'customer_dr' => "DR{$this->n}",
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-01', 'issue_type_id' => IssueType::where('code', 'wrong_sku_delivered')->value('id'),
            'pcs_claimed' => $pcs, 'source' => 'customer', 'stage' => $stage, 'created_at' => $at, 'updated_at' => $at, 'deleted_at' => $deleted,
        ]));
        RequestLine::create(['request_id' => $r->id, 'item_code' => $item, 'item_desc' => 'x', 'pcs' => $pcs, 'price_per_pc' => '1', 'amount' => $amount]);

        return $r;
    }

    private function list(string $query = '')
    {
        $user = $this->as('admin');

        return $this->assertMaxQueries(3, fn () => $user->getJson('/api/items'.$query)->assertOk());
    }

    public function test_only_items_view_opens_the_page_and_the_list(): void
    {
        $this->getJson('/api/items')->assertUnauthorized();
        $this->get('/items')->assertRedirect('/login');

        foreach (['logistics', 'account_specialist'] as $role) {
            $this->as($role)->getJson('/api/items')->assertForbidden();
            $this->as($role)->get('/items')->assertForbidden();
        }
        $this->as('admin')->get('/items')->assertOk()->assertSee('<main id="main"', false)->assertSee('data-k="items"', false);
    }

    public function test_the_page_shell_costs_one_query_and_the_nav_lists_items_for_admin_only(): void
    {
        $admin = $this->as('admin');
        $admin->getJson('/api/me'); // warms the role cache

        $this->assertMaxQueries(1, fn () => $admin->get('/items')->assertOk());
        $this->assertContains('items', $this->as('admin')->getJson('/api/me')->json('pages.*.key'));
        $this->assertNotContains('items', $this->as('logistics')->getJson('/api/me')->json('pages.*.key'));
    }

    public function test_lists_items_with_their_unit_and_pieces_per_unit(): void
    {
        $this->item('14000001', 'LARGE WHITE', 'White', 'TRA', '30.000', '2026-12-22 02:30:00');
        $this->item('14000000', 'CAGE FREE 10S', 'Brown', 'BDL', '20.000');

        $r = $this->list('?sort=name&dir=asc');

        $r->assertJsonPath('items.0', ['id' => 2, 'code' => '14000000', 'name' => 'CAGE FREE 10S', 'type' => 'Brown', 'unit' => 'BDL', 'per' => '20',
            'n' => 0, 'pcs' => 0, 'amt' => '0', 'last' => null])
            ->assertJsonPath('items.1.per', '30')->assertJsonPath('total', 2)->assertJsonPath('all', 2)->assertJsonPath('claimed', 0);
        $this->assertStringStartsWith('2026-12-22T', $r->json('synced')); // newest sync, an ISO time
        $this->assertSame('14000000', $r->json('items.0.code')); // a code is text
    }

    public function test_counts_claims_pieces_and_amount_the_agreed_way(): void
    {
        $this->item('A', 'Alpha');
        $this->item('B', 'Beta');
        $this->claim('A', 30, '240.00', 'issued', '2026-12-10 09:00:00');
        $this->claim('A', 10, '80.50', 'used', '2026-12-12 09:00:00');
        $this->claim('A', 20, '160.00', 'filed', '2026-12-14 09:00:00');        // counted, no amount yet
        $this->claim('A', 99, '999.00', 'rejected', '2026-12-15 09:00:00');     // not counted
        $this->claim('A', 98, '998.00', 'covered', '2026-12-15 09:00:00');      // not counted
        $this->claim('A', 97, '997.00', 'issued', '2026-12-15 09:00:00', '2026-12-16 00:00:00'); // deleted: not counted
        $this->claim('B', 0, '0.00', 'issued');                                   // a line with no returned pieces

        $r = $this->list('?sort=name&dir=asc');

        $r->assertJsonPath('items.0.code', 'A')->assertJsonPath('items.0.n', 3)->assertJsonPath('items.0.pcs', 60)
            ->assertJsonPath('items.1.n', 0)->assertJsonPath('claimed', 1);
        $this->assertEquals(320.5, $r->json('items.0.amt')); // issued + used only
        $this->assertStringStartsWith('2026-12-14', $r->json('items.0.last')); // the newest counted request
        $this->assertEquals(60, $r->json('totals.pcs'));
        $this->assertEquals(320.5, $r->json('totals.amt'));
        $this->assertSame(3, $r->json('totals.claims'));
    }

    public function test_a_request_with_two_items_is_one_claim_in_the_total_and_one_for_each_item(): void
    {
        $this->item('A', 'Alpha');
        $this->item('B', 'Beta');
        $r = $this->claim('A', 5, '10.00');
        RequestLine::create(['request_id' => $r->id, 'item_code' => 'B', 'item_desc' => 'y', 'pcs' => 7, 'price_per_pc' => '1', 'amount' => '7.00']);

        $res = $this->list('?sort=name&dir=asc');

        $res->assertJsonPath('items.0.n', 1)->assertJsonPath('items.1.n', 1)->assertJsonPath('totals.claims', 1)->assertJsonPath('totals.pcs', 12);
    }

    public function test_the_start_order_is_amount_biggest_first_then_name(): void
    {
        $this->item('A', 'Alpha');
        $this->item('B', 'Beta');
        $this->item('C', 'Charlie');
        $this->claim('B', 5, '50.00');
        $this->claim('C', 5, '70.00');

        $this->assertSame(['C', 'B', 'A'], $this->list()->json('items.*.code'));
    }

    public function test_sorts_by_each_column_and_an_unknown_one_falls_back_to_amount(): void
    {
        $this->item('A', 'Zed', 'White');
        $this->item('B', 'Amy', 'Brown');
        $this->item('C', 'Moe', null);
        $this->claim('A', 50, '5.00', 'issued', '2026-12-01 09:00:00');
        $this->claim('B', 5, '9.00', 'issued', '2026-12-09 09:00:00');
        $this->claim('B', 5, '9.00', 'issued', '2026-12-09 09:00:00');

        $this->assertSame(['B', 'C', 'A'], $this->list('?sort=name&dir=asc')->json('items.*.code'));
        $this->assertSame(['A', 'C', 'B'], $this->list('?sort=name&dir=desc')->json('items.*.code'));
        $this->assertSame(['A', 'B'], array_slice($this->list('?sort=type&dir=desc')->json('items.*.code'), 0, 2));
        $this->assertSame('B', $this->list('?sort=n&dir=desc')->json('items.0.code'));
        $this->assertSame('A', $this->list('?sort=pcs&dir=desc')->json('items.0.code'));
        $this->assertSame('B', $this->list('?sort=amt&dir=desc')->json('items.0.code'));
        $this->assertSame('B', $this->list('?sort=last&dir=desc')->json('items.0.code'));
        $this->assertSame('B', $this->list('?sort=bogus')->json('items.0.code'));
    }

    public function test_search_by_name_code_and_type_and_the_claimed_chip(): void
    {
        $this->item('14000000', 'CAGE FREE 10S', 'Brown');
        $this->item('15000000', 'LARGE WHITE', 'White');
        $this->item('16000000', 'QUAIL', 'Quail');
        $this->claim('15000000', 5, '5.00');

        $this->list('?q=cage')->assertJsonPath('total', 1)->assertJsonPath('all', 3)->assertJsonPath('items.0.code', '14000000');
        $this->list('?q=1500')->assertJsonPath('items.0.name', 'LARGE WHITE');
        $this->list('?q=quail')->assertJsonPath('total', 1);
        $this->list('?q=%25')->assertJsonPath('total', 0); // a % is text, not a wildcard
        $this->list('?show=claimed')->assertJsonPath('total', 1)->assertJsonPath('claimed', 1)->assertJsonPath('all', 3)->assertJsonPath('items.0.code', '15000000');
        $this->list('?show=claimed&q=cage')->assertJsonPath('total', 0);
    }

    public function test_pages_of_25_and_a_page_past_the_end_is_the_last(): void
    {
        foreach (range(1, 27) as $i) {
            $this->item(sprintf('I%02d', $i), sprintf('Item %02d', $i));
        }

        $first = $this->list('?sort=name&dir=asc');
        $this->assertCount(25, $first->json('items'));
        $first->assertJsonPath('pages', 2)->assertJsonPath('total', 27);

        $last = $this->list('?sort=name&dir=asc&page=9');
        $last->assertJsonPath('page', 2)->assertJsonCount(2, 'items')->assertJsonPath('items.0.code', 'I26');
    }

    public function test_a_search_pages_through_its_own_items_and_the_totals_still_count_them_all(): void
    {
        foreach (range(1, 30) as $i) {
            $this->item(sprintf('I%02d', $i), ($i % 2 ? 'Odd ' : 'Even ').sprintf('%02d', $i));
        }
        $this->claim('I02', 4, '40.00');
        $this->claim('I03', 6, '60.00');

        // 15 match: a full page, then the totals are still over all 30 items
        $odd = $this->list('?q=odd&sort=name&dir=asc');
        $odd->assertJsonPath('total', 15)->assertJsonPath('pages', 1)->assertJsonCount(15, 'items')->assertJsonPath('all', 30)
            ->assertJsonPath('claimed', 2)->assertJsonPath('totals.claims', 2)->assertJsonPath('totals.pcs', 10);
        $this->assertEquals(100, $odd->json('totals.amt')); // SQLite gives a number, MySQL '100.00'
        $this->assertSame([], array_values(array_filter($odd->json('items'), fn ($i) => ! str_starts_with($i['name'], 'Odd'))));

        // a page past the end of the search, but not of the items, is the search's last page, with none of the others
        $this->list('?q=odd&sort=name&dir=asc&page=2')->assertJsonPath('page', 1)->assertJsonCount(15, 'items')->assertJsonPath('items.0.name', 'Odd 01');
        // past every item: still the search's last page
        $this->list('?q=odd&page=40')->assertJsonPath('page', 1)->assertJsonCount(15, 'items');
        // nothing matches: no rows, the totals stay
        $this->list('?q=zzz&page=3')->assertJsonPath('page', 1)->assertJsonPath('items', [])->assertJsonPath('total', 0)->assertJsonPath('all', 30)->assertJsonPath('totals.pcs', 10);
    }

    public function test_an_empty_list_is_a_valid_answer(): void
    {
        $this->list()->assertJsonPath('items', [])->assertJsonPath('all', 0)->assertJsonPath('synced', null)
            ->assertJsonPath('totals.claims', 0)->assertJsonPath('totals.amt', '0');
    }

    public function test_there_is_no_way_to_change_an_item(): void
    {
        $this->item('A', 'Alpha');
        $admin = $this->as('admin');

        $admin->patchJson('/api/items/A', ['active' => false])->assertNotFound();
        $admin->postJson('/api/items')->assertStatus(405);
        $this->assertSame(0, DB::table('activity_logs')->count());
    }

    // ----- slice 19c: the latest claims and Sync from BOS -----

    private function claimsOf(string $code)
    {
        $user = $this->as('admin');

        return $this->assertMaxQueries(2, fn () => $user->getJson('/api/items/'.$code.'/claims')->assertOk());
    }

    public function test_the_latest_five_claims_newest_first_with_what_the_drawer_shows(): void
    {
        $this->item('A', 'Alpha');
        $this->item('B', 'Beta');
        foreach (range(1, 7) as $d) {
            $this->claim('A', $d, '1.00', 'issued', sprintf('2026-12-%02d 09:00:00', $d));
        }
        $this->claim('B', 99, '1.00', 'issued', '2026-12-20 09:00:00'); // another item: never leaks in

        $r = $this->claimsOf('A');

        $this->assertSame([7, 6, 5, 4, 3], $r->json('items.*.pcs'));
        $r->assertJsonPath('items.0.ticket', 'RTV-7-7')->assertJsonPath('items.0.customer', 'Customer 7')
            ->assertJsonPath('items.0.stage', 'issued')->assertJsonPath('items.0.label', 'Ready');
        $this->assertIsInt($r->json('items.0.id'));
    }

    public function test_claims_leave_out_what_the_numbers_leave_out_and_a_double_line_is_one_row(): void
    {
        $this->item('A', 'Alpha');
        $this->claim('A', 5, '5.00', 'rejected');
        $this->claim('A', 5, '5.00', 'covered');
        $this->claim('A', 5, '5.00', 'issued', '2026-12-10 09:00:00', '2026-12-11 00:00:00'); // deleted
        $this->claim('A', 0, '0.00', 'issued');                                                   // nothing returned
        $kept = $this->claim('A', 4, '4.00', 'filed', '2026-12-12 09:00:00');
        RequestLine::create(['request_id' => $kept->id, 'item_code' => 'A', 'item_desc' => 'x', 'pcs' => 6, 'price_per_pc' => '1', 'amount' => '6.00']); // the SKU repeats

        $r = $this->claimsOf('A');

        $r->assertJsonCount(1, 'items')->assertJsonPath('items.0.pcs', 10)->assertJsonPath('items.0.label', 'To verify');
        $this->claimsOf('NOPE')->assertJsonPath('items', []);
    }

    public function test_claims_need_items_view(): void
    {
        $this->getJson('/api/items/A/claims')->assertUnauthorized();
        $this->as('logistics')->getJson('/api/items/A/claims')->assertForbidden();
    }

    public function test_the_list_says_if_you_may_sync_and_how_the_last_run_went(): void
    {
        $this->item('A', 'Alpha');
        $this->list()->assertJsonPath('run', null)->assertJsonPath('can.sync', true);

        SyncRun::create(['type' => 'items', 'status' => 'failed', 'started_at' => '2026-12-21 02:30:00', 'finished_at' => '2026-12-21 02:30:05']);
        SyncRun::create(['type' => 'items', 'status' => 'done', 'started_at' => '2026-12-22 02:30:00', 'finished_at' => '2026-12-22 02:30:05']);
        SyncRun::create(['type' => 'customers', 'status' => 'failed', 'started_at' => '2026-12-23 02:30:00']); // another job: ignored

        $r = $this->list();
        $r->assertJsonPath('run.status', 'done');
        $this->assertStringStartsWith('2026-12-22T02:30:00', $r->json('run.at'));

        // someone who can view but not sync (given items.view by an admin) gets can.sync false
        $perm = DB::table('permissions')->where('code', 'items.view')->value('id');
        DB::table('role_permissions')->insert(['role_id' => Role::where('code', 'logistics')->value('id'), 'permission_id' => $perm]);
        Role::forgetCache();
        $logistics = $this->as('logistics');
        $this->assertMaxQueries(3, fn () => $logistics->getJson('/api/items')->assertOk()->assertJsonPath('can.sync', false));
    }

    public function test_sync_queues_the_job_logs_who_asked_and_a_double_click_does_nothing(): void
    {
        Queue::fake();
        $admin = $this->as('admin');

        $this->assertMaxQueries(3, fn () => $admin->postJson('/api/items/sync')->assertStatus(202)->assertJsonPath('queued', true));
        Queue::assertPushed(SyncItems::class, 1);
        $log = DB::table('activity_logs')->where('action', 'item.sync_requested')->sole();
        $this->assertSame(['user', null], [$log->actor_type, $log->subject_type]);

        $this->assertMaxQueries(1, fn () => $admin->postJson('/api/items/sync')->assertStatus(202)->assertJsonPath('queued', false));
        Queue::assertPushed(SyncItems::class, 1); // still one
        $this->assertSame(1, DB::table('activity_logs')->where('action', 'item.sync_requested')->count());
    }

    public function test_only_items_sync_may_press_the_button(): void
    {
        Queue::fake();

        $this->postJson('/api/items/sync')->assertUnauthorized();
        $this->as('logistics')->postJson('/api/items/sync')->assertForbidden();
        $this->as('account_specialist')->postJson('/api/items/sync')->assertForbidden();
        Queue::assertNothingPushed();
        $this->assertSame(0, DB::table('activity_logs')->count());
    }
}
