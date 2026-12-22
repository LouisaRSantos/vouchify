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

/** Find: GET /api/requests/find (slice 29), the phone egg and the desktop page search. */
class RequestFindTest extends TestCase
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

    private function as(string $role, ?User $user = null): static
    {
        $user ??= User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
        Role::cached($user->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function make(string $stage = 'filed', array $over = [], string $customer = 'Maria Santos', ?string $email = null): VoucherRequest
    {
        $this->n++;
        $c = Customer::firstOrCreate(['email' => $email ?? str_replace(' ', '.', strtolower($customer)).'@example.com'], ['name' => $customer]);

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-{$this->n}-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "MADBDR000{$this->n}", 'customer_dr' => "DR{$this->n}",
            'shopify_order_name' => "CRS{$this->n}", 'dr_date' => '2026-12-18', 'issue_type_id' => IssueType::where('code', 'wrong_sku_delivered')->value('id'),
            'pcs_claimed' => 5, 'source' => 'customer', 'stage' => $stage, ...$over,
        ]));
    }

    private function find(string $q = '', string $role = 'admin', ?User $user = null)
    {
        $as = $this->as($role, $user);

        return $this->assertMaxQueries(2, fn () => $as->getJson('/api/requests/find?q='.urlencode($q))->assertOk());
    }

    public function test_it_matches_ticket_dr_order_ra_number_name_and_email(): void
    {
        $a = $this->make('filed', ['ra_no' => 'RA-777'], 'Maria Santos', 'maria@shop.test');
        $b = $this->make('filed', [], 'Juan Cruz');

        $ids = fn (string $q) => $this->find($q)->json('items.*.id');

        $this->assertSame([$a->id], $ids('RTV-1-1'));
        $this->assertSame([$b->id], $ids('madbdr0002'));
        $this->assertSame([$b->id], $ids('CRS2'));
        $this->assertSame([$a->id], $ids('RA-777'));
        $this->assertSame([$b->id], $ids('cruz'));
        $this->assertSame([$a->id], $ids('maria@shop'));
        $this->assertSame([], $ids('nobody'));
    }

    public function test_an_empty_search_gives_the_newest_eight_and_the_item_has_no_bos_fields(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $last = $this->make('approved');
        }

        $res = $this->find();

        $this->assertCount(8, $res->json('items'));
        $this->assertSame($last->id, $res->json('items.0.id'));
        $this->assertSame(
            ['id', 'ticket', 'customer', 'dr', 'pcs', 'stage', 'status', 'waiting'],
            array_keys($res->json('items.0')),
        );
    }

    public function test_the_ones_that_need_you_come_first(): void
    {
        $filed = $this->make('filed');
        $this->make('issued');
        $this->make('used');

        $res = $this->find()->json('items'); // the admin can endorse, so a filed one waits for them

        $this->assertSame($filed->id, $res[0]['id']);
        $this->assertTrue($res[0]['waiting']);
        $this->assertFalse($res[1]['waiting']);
    }

    public function test_the_endorser_does_not_wait_for_their_own_endorsement(): void
    {
        $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
        $mine = $this->make('endorsed', ['endorsed_by' => $admin->id, 'endorsed_at' => now()]);
        $other = User::factory()->create();
        $theirs = $this->make('endorsed', ['endorsed_by' => $other->id, 'endorsed_at' => now()]);

        $res = $this->find('', 'admin', $admin)->json('items');

        $this->assertSame([$theirs->id, $mine->id], array_column($res, 'id'));
        $this->assertSame([true, false], array_column($res, 'waiting'));
    }

    public function test_an_account_specialist_finds_only_their_own_and_unassigned_ra_requests(): void
    {
        $paolo = User::factory()->create(['role_id' => Role::where('code', 'account_specialist')->value('id')]);
        $mine = $this->make('filed', ['account_specialist_id' => $paolo->id]);
        $this->make('filed', ['account_specialist_id' => User::factory()->create()->id]);
        $this->make('filed');
        $ra = $this->make('filed', ['source' => 'ra']);

        $this->assertEqualsCanonicalizing(
            [$mine->id, $ra->id],
            $this->find('Maria', 'account_specialist', $paolo)->json('items.*.id'),
        );
    }

    public function test_logistics_finds_every_request(): void
    {
        $this->make('endorsed', ['account_specialist_id' => User::factory()->create()->id]);
        $this->make('filed');

        $this->assertCount(2, $this->find('', 'logistics')->json('items'));
    }

    public function test_a_deleted_request_is_not_found(): void
    {
        $this->make('filed')->delete();

        $this->assertSame([], $this->find()->json('items'));
    }

    public function test_wildcards_are_literal(): void
    {
        $this->make('filed');

        $this->assertSame([], $this->find('%')->json('items'));
        $this->assertSame([], $this->find('_')->json('items'));
        $this->assertSame([], $this->find(str_repeat('x', 100))->json('items')); // cut to 60 characters, still no match
    }

    public function test_it_needs_requests_view_and_a_session(): void
    {
        $this->getJson('/api/requests/find')->assertUnauthorized();

        $role = Role::create(['code' => 'nobody', 'name' => 'Nobody']);
        $user = User::factory()->create(['role_id' => $role->id]);
        $this->as('nobody', $user)->getJson('/api/requests/find')->assertForbidden();
    }
}
