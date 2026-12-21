<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\IssueType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\VoucherRequest;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Who sees which requests: view_all sees everything, view_own only what is assigned to them. */
class RequestAccessTest extends TestCase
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

    /** Signed in the way a real browser is (a user id in the session), with the role cache warm. */
    private function signIn(User $user): static
    {
        Role::cached($user->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function staff(string $role, string $name = 'Staff'): User
    {
        return User::factory()->create(['name' => $name, 'role_id' => Role::where('code', $role)->value('id')]);
    }

    private function request(?User $specialist, string $customer = 'Maria Santos'): VoucherRequest
    {
        $this->n++;
        $c = Customer::firstOrCreate(['email' => str_replace(' ', '.', strtolower($customer)).'@example.com'], ['name' => $customer]);

        return VoucherRequest::create([
            'ticket_no' => "RTV-{$this->n}-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "DR{$this->n}", 'customer_dr' => "DR{$this->n}",
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-18', 'issue_type_id' => IssueType::where('code', 'wrong_sku_delivered')->value('id'),
            'pcs_claimed' => 5, 'source' => 'customer', 'stage' => 'filed', 'account_specialist_id' => $specialist?->id,
        ]);
    }

    private function tickets(User $user, string $query = ''): array
    {
        return collect($this->signIn($user)->getJson('/api/requests'.$query)->assertOk()->json('items'))->pluck('ticket')->all();
    }

    public function test_admin_and_logistics_see_every_request_including_unassigned_ones(): void
    {
        $paolo = $this->staff('account_specialist', 'Paolo');
        $a = $this->request($paolo);
        $b = $this->request(null);

        foreach (['admin', 'logistics'] as $role) {
            $this->assertEqualsCanonicalizing([$a->ticket_no, $b->ticket_no], $this->tickets($this->staff($role, $role)), $role);
        }
    }

    public function test_an_account_specialist_sees_only_the_requests_assigned_to_them(): void
    {
        $paolo = $this->staff('account_specialist', 'Paolo');
        $lia = $this->staff('account_specialist', 'Lia');
        $mine = $this->request($paolo);
        $this->request($lia);
        $this->request(null);

        $this->assertSame([$mine->ticket_no], $this->tickets($paolo));
        $this->assertSame([], $this->tickets($this->staff('account_specialist', 'New one')));
    }

    public function test_search_and_paging_stay_inside_what_they_may_see(): void
    {
        $paolo = $this->staff('account_specialist', 'Paolo');
        $lia = $this->staff('account_specialist', 'Lia');
        $mine = $this->request($paolo, 'Maria Santos');
        $this->request($lia, 'Maria Santos'); // same customer name, someone else's request

        $this->assertSame([$mine->ticket_no], $this->tickets($paolo, '?q=Maria'));
        $this->assertSame([], $this->tickets($paolo, '?q='.urlencode($this->request($lia)->ticket_no)), 'searching for another specialist\'s ticket finds nothing');
    }

    public function test_the_list_costs_three_queries_for_everyone(): void
    {
        $paolo = $this->staff('account_specialist');
        $this->request($paolo);

        foreach ([$paolo, $this->staff('admin'), $this->staff('logistics')] as $user) {
            $signedIn = $this->signIn($user);
            $this->assertMaxQueries(3, fn () => $signedIn->getJson('/api/requests')->assertOk());
        }
    }

    public function test_the_page_and_the_nav_are_open_to_view_own_and_view_all_but_not_to_others(): void
    {
        foreach (['admin', 'logistics', 'account_specialist'] as $role) {
            $user = $this->staff($role);
            $this->signIn($user)->get('/requests')->assertOk();
            $me = $this->signIn($user)->getJson('/api/me')->assertOk();
            $this->assertContains('requests', $me->json('pages.*.key'), $role);
            $this->assertTrue($me->json('find'), $role);
        }

        // someone whose role has neither permission
        $role = Role::create(['code' => 'viewer', 'name' => 'Viewer', 'is_system' => false]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $this->signIn($user)->get('/requests')->assertForbidden();
        $this->signIn($user)->getJson('/api/requests')->assertForbidden();
        $me = $this->signIn($user)->getJson('/api/me');
        $this->assertNotContains('requests', $me->json('pages.*.key'));
        $this->assertFalse($me->json('find'));
    }

    public function test_the_one_time_migration_moves_exactly_the_two_roles_and_two_permissions(): void
    {
        $as = Role::where('code', 'account_specialist')->first();
        $logistics = Role::where('code', 'logistics')->first();
        $all = Permission::where('code', 'requests.view_all')->value('id');
        $own = Permission::where('code', 'requests.view_own')->value('id');
        $beforeAs = $as->permissions()->pluck('code')->sort()->values()->all();
        $adminBefore = Role::where('code', 'admin')->first()->permissions()->count();

        // an install made before this change: AS holds view_all, nobody holds view_own, Logistics lacks view_all
        DB::table('role_permissions')->where('permission_id', $own)->delete();
        DB::table('role_permissions')->insertOrIgnore(['role_id' => $as->id, 'permission_id' => $all]);
        DB::table('role_permissions')->where(['role_id' => $logistics->id, 'permission_id' => $all])->delete();

        (require database_path('migrations/2026_12_21_000007_split_request_view_permissions.php'))->up();
        (require database_path('migrations/2026_12_21_000007_split_request_view_permissions.php'))->up(); // safe twice

        $this->assertSame($beforeAs, $as->permissions()->pluck('code')->sort()->values()->all());
        $this->assertContains('requests.view_all', $logistics->permissions()->pluck('code')->all());
        $this->assertContains('requests.view_own', Role::where('code', 'admin')->first()->permissions()->pluck('code')->all());
        $this->assertSame($adminBefore, Role::where('code', 'admin')->first()->permissions()->count());
    }

    public function test_the_migration_does_nothing_on_a_fresh_install_without_roles(): void
    {
        DB::table('role_permissions')->delete();
        DB::table('roles')->delete();
        DB::table('permissions')->delete();

        (require database_path('migrations/2026_12_21_000007_split_request_view_permissions.php'))->up();

        $this->assertSame(0, DB::table('permissions')->count());
    }
}
