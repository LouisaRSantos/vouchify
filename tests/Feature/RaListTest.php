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

/** The staff RA records page (slice 28): the shell and GET /api/ras. Read only. */
class RaListTest extends TestCase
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

    /** One request: from RA by default (a customer one must never be listed). */
    private function req(string $name = 'Maria Santos', string $source = 'ra', ?User $as = null, ?string $ra = null, string $amount = '250.00', string $pcs = '12'): VoucherRequest
    {
        $this->n++;
        $c = Customer::firstOrCreate(['email' => "c{$this->n}@example.com"], ['name' => mb_strtoupper($name)]);

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-{$this->n}-{$this->n}".($source === 'ra' ? '-RA' : ''), 'ra_no' => $source === 'ra' ? ($ra ?? "RA-{$this->n}") : null,
            'customer_id' => $c->id, 'dr_no' => "DR{$this->n}", 'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-01',
            'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'), 'pcs_claimed' => $pcs, 'amount_computed' => $amount,
            'source' => $source, 'stage' => 'filed', 'account_specialist_id' => $as?->id,
        ]));
    }

    private function list(string $role = 'admin', string $query = '')
    {
        $user = $this->staff($role);

        return $this->assertMaxQueries(3, fn () => $this->acting($user)->getJson('/api/ras'.$query)->assertOk());
    }

    public function test_only_ras_view_opens_the_page_and_the_list(): void
    {
        $this->getJson('/api/ras')->assertUnauthorized();
        $this->get('/ras')->assertRedirect('/login');

        $nobody = Role::forceCreate(['code' => 'plain', 'name' => 'Plain']);
        $user = User::factory()->create(['role_id' => $nobody->id]);
        $this->acting($user)->getJson('/api/ras')->assertForbidden();
        $this->acting($user)->get('/ras')->assertForbidden();

        foreach (['admin', 'account_specialist'] as $role) {
            $this->acting($this->staff($role))->get('/ras')->assertOk()->assertSee('<main id="main"', false)->assertSee('data-k="ras"', false);
        }
    }

    public function test_the_shell_is_one_query_and_carries_no_data(): void
    {
        $this->req('Maria Santos');
        $user = $this->staff('admin');

        $this->assertMaxQueries(1, fn () => $this->acting($user)->get('/ras')->assertOk()->assertDontSee('MARIA SANTOS'));
    }

    public function test_it_lists_only_ra_requests_with_their_fields(): void
    {
        $this->req('Maria Santos', 'customer');
        $this->req('Maria Santos', 'import');
        $ra = $this->req('Juan Cruz', 'ra', null, 'RA-2040', '1250.50', '7');

        $r = $this->list();

        $r->assertJsonPath('total', 1)->assertJsonCount(1, 'items');
        $r->assertJsonPath('items.0.id', $ra->id)
            ->assertJsonPath('items.0.ra', 'RA-2040')
            ->assertJsonPath('items.0.customer', 'JUAN CRUZ')
            ->assertJsonPath('items.0.pcs', 7)
            ->assertJsonPath('items.0.issue', 'Returned breakages')
            ->assertJsonPath('items.0.amount', '1250.50')
            ->assertJsonPath('items.0.ticket', $ra->ticket_no);
    }

    public function test_a_deleted_request_is_not_listed(): void
    {
        $this->req('Maria Santos')->delete();

        $this->list()->assertJsonPath('total', 0);
    }

    public function test_an_account_specialist_sees_their_own_and_unassigned_ones_only(): void
    {
        $me = $this->staff('account_specialist');
        $other = $this->staff('account_specialist');
        $mine = $this->req('Mine', 'ra', $me);
        $free = $this->req('Free', 'ra', null);
        $this->req('Theirs', 'ra', $other);

        $r = $this->assertMaxQueries(3, fn () => $this->acting($me)->getJson('/api/ras')->assertOk());

        $r->assertJsonPath('total', 2);
        $this->assertEqualsCanonicalizing([$mine->id, $free->id], array_column($r->json('items'), 'id'));
    }

    public function test_admin_sees_every_one(): void
    {
        $this->req('A', 'ra', $this->staff('account_specialist'));
        $this->req('B', 'ra', null);

        $this->list('admin')->assertJsonPath('total', 2);
    }

    public function test_search_by_name_ra_dr_and_request_number(): void
    {
        $a = $this->req('Maria Santos', 'ra', null, 'RA-9001');
        $this->req('Juan Cruz', 'ra', null, 'RA-9002');

        $this->list('admin', '?q=maria')->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $a->id);
        $this->list('admin', '?q=RA-9002')->assertJsonPath('total', 1)->assertJsonPath('items.0.customer', 'JUAN CRUZ');
        $this->list('admin', '?q='.$a->dr_no)->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $a->id);
        $this->list('admin', '?q='.$a->ticket_no)->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $a->id);
        $this->list('admin', '?q=nobody')->assertJsonPath('total', 0)->assertJsonPath('items', []);
        $this->list('admin', '?q=%25')->assertJsonPath('total', 0); // a % is text, not a wildcard
    }

    public function test_newest_first_then_sorted_and_paged(): void
    {
        foreach (range(1, 12) as $i) {
            $this->req("Name {$i}", 'ra', null, "RA-{$i}", (string) ($i * 10).'.00', (string) $i);
        }

        $r = $this->list();
        $r->assertJsonPath('total', 12)->assertJsonPath('pages', 2)->assertJsonCount(10, 'items')->assertJsonPath('items.0.ra', 'RA-12');
        $this->list('admin', '?page=2')->assertJsonCount(2, 'items')->assertJsonPath('items.0.ra', 'RA-2');
        $this->list('admin', '?page=99')->assertJsonPath('page', 2);
        $this->list('admin', '?sort=amount&dir=asc')->assertJsonPath('items.0.ra', 'RA-1');
        $this->list('admin', '?sort=amount&dir=desc')->assertJsonPath('items.0.ra', 'RA-12');
        $this->list('admin', '?sort=pcs&dir=desc')->assertJsonPath('items.0.pcs', 12);
        $this->list('admin', '?sort=name&dir=asc')->assertJsonPath('items.0.customer', 'NAME 1');
        $this->list('admin', '?sort=bogus')->assertJsonPath('items.0.ra', 'RA-12');
    }

    public function test_an_empty_list_is_one_empty_page(): void
    {
        $this->list()->assertJsonPath('total', 0)->assertJsonPath('pages', 1)->assertJsonPath('items', []);
    }
}
