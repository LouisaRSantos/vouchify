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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** GET /api/pulse: the stamp the screens poll to know when to read their data again (docs/optimization.md, Polling). */
class PulseTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class]);
        Carbon::setTestNow('2026-12-21 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(string $role, ?User $user = null): static
    {
        $user ??= User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
        Role::cached($user->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function make(array $over = []): VoucherRequest
    {
        $this->n++;
        $c = Customer::firstOrCreate(['email' => 'maria@example.com'], ['name' => 'Maria Santos']);

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-{$this->n}-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "DR{$this->n}", 'customer_dr' => "DR{$this->n}",
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-18', 'issue_type_id' => IssueType::where('code', 'wrong_sku_delivered')->value('id'),
            'pcs_claimed' => 5, 'source' => 'customer', 'stage' => 'filed', ...$over,
        ]));
    }

    private function stamp(string $role = 'admin', ?User $user = null): string
    {
        $staff = $this->as($role, $user);

        return $this->assertMaxQueries(2, fn () => $staff->getJson('/api/pulse')->assertOk()->json('stamp'));
    }

    public function test_the_stamp_is_the_count_and_the_latest_change_in_two_queries(): void
    {
        $this->make();
        $this->make();

        $this->assertSame('2:2026-12-21 09:00:00', $this->stamp());
    }

    public function test_the_stamp_moves_when_a_request_changes_and_not_otherwise(): void
    {
        $r = $this->make();
        $before = $this->stamp();
        $this->assertSame($before, $this->stamp());

        Carbon::setTestNow('2026-12-21 09:05:00');
        $r->update(['stage' => 'endorsed']);

        $this->assertNotSame($before, $this->stamp());
    }

    public function test_a_new_request_or_a_deleted_one_moves_the_stamp(): void
    {
        $a = $this->make();
        $before = $this->stamp();

        $this->make();
        $two = $this->stamp();
        $this->assertNotSame($before, $two);

        $a->delete(); // soft delete: it leaves the list, so the screens must read again
        $this->assertNotSame($two, $this->stamp());
    }

    public function test_an_account_specialist_only_sees_changes_of_their_own_requests(): void
    {
        $mine = User::factory()->create(['role_id' => Role::where('code', 'account_specialist')->value('id')]);
        $this->make(['account_specialist_id' => $mine->id]);
        $other = $this->make();
        $before = $this->stamp('account_specialist', $mine);

        Carbon::setTestNow('2026-12-21 09:30:00');
        $other->update(['stage' => 'endorsed']); // not theirs

        $this->assertSame($before, $this->stamp('account_specialist', $mine));
    }

    public function test_it_carries_only_the_stamp(): void
    {
        $this->make();

        $json = $this->as('admin')->getJson('/api/pulse')->assertOk()->json();

        $this->assertSame(['stamp'], array_keys($json));
    }

    public function test_guests_get_401_and_staff_without_request_access_get_403(): void
    {
        $this->getJson('/api/pulse')->assertUnauthorized();

        $role = Role::create(['code' => 'nobody', 'name' => 'Nobody', 'is_system' => false]);
        Role::cached($role->id);
        $this->as('nobody')->getJson('/api/pulse')->assertForbidden();
    }
}
