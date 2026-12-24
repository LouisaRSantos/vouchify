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

/**
 * The staff Home (slice 25): "Needs you" (the list's ?stage=me and its count), the phone's Home badge in /api/me.
 * One rule, VoucherRequest::needsYou: a filed request waits for someone who can endorse; an endorsed one for someone who can
 * approve and did not endorse it.
 */
class StaffHomeTest extends TestCase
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

    private function user(string $role, string $name = 'Staff'): User
    {
        return User::factory()->create(['name' => $name, 'role_id' => Role::where('code', $role)->value('id')]);
    }

    private function as(User $user): static
    {
        Role::cached($user->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function make(string $stage, ?User $specialist = null, array $over = [], string $customer = 'Maria Santos'): VoucherRequest
    {
        $this->n++;
        $c = Customer::firstOrCreate(['email' => str_replace(' ', '.', strtolower($customer)).'@example.com'], ['name' => $customer]);

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-{$this->n}-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "DR{$this->n}", 'customer_dr' => "DR{$this->n}",
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-18', 'issue_type_id' => IssueType::where('code', 'wrong_sku_delivered')->value('id'),
            'pcs_claimed' => 5, 'source' => 'customer', 'stage' => $stage, 'account_specialist_id' => $specialist?->id, ...$over,
        ]));
    }

    private function list(User $user, string $query = '')
    {
        $client = $this->as($user);

        return $this->assertMaxQueries(3, fn () => $client->getJson('/api/requests'.$query)->assertOk());
    }

    public function test_an_account_specialist_needs_to_act_on_their_own_filed_requests_only(): void
    {
        $as = $this->user('account_specialist');
        $other = $this->user('account_specialist');
        $mine = $this->make('filed', $as);
        $this->make('filed', $other);            // someone else's
        $this->make('filed', null);              // unassigned (not RA): nobody's AS sees it
        $this->make('returned', $as);            // not a turn for staff
        $this->make('endorsed', $as, ['endorsed_by' => $other->id, 'endorsed_at' => now()]); // an AS may approve, and this is not theirs

        $res = $this->list($as, '?stage=me');

        $res->assertJsonPath('counts.me', 2)->assertJsonPath('total', 2)->assertJsonCount(2, 'items');
        $this->assertContains($mine->id, array_column($res->json('items'), 'id'));
        $this->assertSame('', $res->json('own')); // both can endorse and approve: no stage is left out of the chips
    }

    public function test_the_endorser_does_not_need_to_approve_what_they_endorsed(): void
    {
        $as = $this->user('account_specialist');
        $this->make('endorsed', $as, ['endorsed_by' => $as->id, 'endorsed_at' => now()]);

        $this->list($as)->assertJsonPath('counts.me', 0);
    }

    public function test_logistics_needs_the_endorsed_ones_only_and_its_own_chip_is_left_out(): void
    {
        $logistics = $this->user('logistics');
        $as = $this->user('account_specialist');
        $this->make('filed', $as);                                                  // a verifier's turn, not Logistics'
        $this->make('endorsed', $as, ['endorsed_by' => $as->id, 'endorsed_at' => now()]);
        $this->make('endorsed', $as, ['endorsed_by' => $as->id, 'endorsed_at' => now()]);
        $this->make('endorsed', $as, ['endorsed_by' => $logistics->id, 'endorsed_at' => now()]); // endorsed by this person: not theirs

        $res = $this->list($logistics, '?stage=me');

        $res->assertJsonPath('counts.me', 2)->assertJsonPath('total', 2)->assertJsonPath('own', 'logistics');
        $this->assertSame(['endorsed'], array_values(array_unique(array_column($res->json('items'), 'stage'))));
    }

    public function test_the_search_narrows_the_list_but_not_the_count_on_the_chip(): void
    {
        $as = $this->user('account_specialist');
        $this->make('filed', $as, [], 'Maria Santos');
        $this->make('filed', $as, [], 'Pedro Reyes');

        $res = $this->list($as, '?stage=me&q=pedro');

        $res->assertJsonPath('counts.me', 2)->assertJsonPath('total', 1)->assertJsonPath('items.0.customer', 'Pedro Reyes');
    }

    public function test_someone_who_can_neither_endorse_nor_approve_has_no_needs_you_and_the_chip_lists_all(): void
    {
        $role = Role::create(['code' => 'viewer', 'name' => 'Viewer', 'is_system' => false]);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_id' => Permission::where('code', 'requests.view')->value('id')]);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_id' => Permission::where('code', 'requests.every')->value('id')]);
        $viewer = User::factory()->create(['role_id' => $role->id]);
        $this->make('filed');
        $this->make('issued');

        $res = $this->list($viewer, '?stage=me');

        $res->assertJsonPath('counts.me', null)->assertJsonPath('total', 2)->assertJsonPath('own', '');
        $this->as($viewer)->getJson('/api/me')->assertJsonPath('counts', []);
    }

    public function test_the_phone_badge_comes_with_api_me_in_two_queries_and_the_admin_gets_none(): void
    {
        $as = $this->user('account_specialist');
        $this->make('filed', $as);
        $this->make('filed', $as);

        $client = $this->as($as);
        $me = $this->assertMaxQueries(2, fn () => $client->getJson('/api/me')->assertOk());
        $me->assertJsonPath('counts.home', 2);

        $admin = $this->as($this->user('admin'));
        $this->assertMaxQueries(1, fn () => $admin->getJson('/api/me')->assertOk()->assertJsonPath('counts', []));
    }

    public function test_the_dashboard_and_the_home_agree_on_what_needs_the_admin(): void
    {
        $admin = $this->user('admin');
        $as = $this->user('account_specialist');
        $this->make('filed', $as);
        $this->make('filed', null);
        $this->make('endorsed', $as, ['endorsed_by' => $as->id, 'endorsed_at' => now()]);
        $this->make('endorsed', $as, ['endorsed_by' => $admin->id, 'endorsed_at' => now()]); // the admin endorsed this one
        $this->make('returned', $as);

        $home = $this->list($admin)->json('counts.me');
        $dash = $this->as($admin)->getJson('/api/dashboard')->assertOk()->json('need.n');

        $this->assertSame(3, $home);
        $this->assertSame($home, $dash);
    }

    /** QA-09: an imported request is view only, so it needs nobody, on the list, the badge, Home and the Dashboard alike. */
    public function test_an_imported_request_needs_nobody(): void
    {
        $as = $this->user('account_specialist');
        $admin = $this->user('admin');
        $logistics = $this->user('logistics');
        $this->make('filed', $as, ['source' => 'import', 'customer_dr' => null]);
        $this->make('endorsed', $as, ['source' => 'import', 'customer_dr' => null, 'endorsed_by' => $as->id]);
        $real = $this->make('filed', $as);
        $sent = $this->make('endorsed', $as, ['endorsed_by' => $as->id]);

        foreach ([[$as, 1, $real], [$logistics, 1, $sent], [$admin, 2, $real]] as [$who, $n, $next]) {
            $list = $this->list($who, '?stage=me');
            $this->assertSame([$n, $n], [$list->json('total'), $list->json('counts.me')]);
            $this->assertSame($next->id, $this->next($who)->json('next.id'));
        }
        $this->assertSame(1, $this->as($as)->getJson('/api/me')->json('counts.home'));
        $this->assertSame(2, $this->as($admin)->getJson('/api/dashboard')->json('need.n'));
        $this->assertSame(4, $this->list($admin)->json('total')); // still listed
    }

    public function test_the_home_page_is_a_one_query_shell_and_the_requests_page_still_is(): void
    {
        $as = $this->user('account_specialist');

        $client = $this->as($as);
        $this->assertMaxQueries(1, fn () => $client->get('/home')->assertOk());
        $client = $this->as($as);
        $this->assertMaxQueries(1, fn () => $client->get('/requests')->assertOk());
    }

    // ---- 25b: Up next (GET /api/staff/home) ----

    private function next(User $user)
    {
        $client = $this->as($user);

        return $this->assertMaxQueries(2, fn () => $client->getJson('/api/staff/home')->assertOk());
    }

    private function photo(VoucherRequest $r, string $mime = 'image/jpeg', string $source = 'upload'): int
    {
        return DB::table('request_photos')->insertGetId(['request_id' => $r->id, 'source' => $source, 'path' => 'p/'.uniqid(), 'name' => 'proof', 'mime' => $mime]);
    }

    public function test_up_next_is_the_oldest_request_that_needs_you_in_two_queries(): void
    {
        $as = $this->user('account_specialist');
        $other = $this->user('account_specialist');
        $this->make('filed', $other, ['created_at' => now()->subDays(20)]); // older, but someone else's
        $this->make('returned', $as, ['created_at' => now()->subDays(15)]);  // not a turn
        $newer = $this->make('filed', $as, ['created_at' => now()->subDays(2)]);
        $oldest = $this->make('filed', $as, ['created_at' => now()->subDays(9)], 'Pedro Reyes');

        $res = $this->next($as);

        $res->assertJsonPath('next.id', $oldest->id)->assertJsonPath('next.ticket', $oldest->ticket_no)->assertJsonPath('next.customer', 'Pedro Reyes')
            ->assertJsonPath('next.pcs', 5)->assertJsonPath('next.issue', 'Wrong SKU delivered')->assertJsonPath('next.dr', $oldest->dr_no)
            ->assertJsonPath('next.action', 'Verify')->assertJsonPath('next.stage', 'filed')->assertJsonPath('next.photo', null)->assertJsonPath('next.warning', null);
        $this->assertNotSame($newer->id, $res->json('next.id'));
    }

    public function test_logistics_is_asked_to_check_the_dr_of_an_endorsed_request(): void
    {
        $logistics = $this->user('logistics');
        $as = $this->user('account_specialist');
        $this->make('filed', $as);
        $endorsed = $this->make('endorsed', $as, ['endorsed_by' => $as->id, 'endorsed_at' => now()]);

        $this->next($logistics)->assertJsonPath('next.id', $endorsed->id)->assertJsonPath('next.action', 'Check DR for');
    }

    public function test_up_next_is_null_when_nothing_waits_and_costs_one_query_for_someone_who_cannot_act(): void
    {
        $as = $this->user('account_specialist');
        $this->make('returned', $as);
        $this->next($as)->assertJsonPath('next', null);

        $role = Role::create(['code' => 'viewer', 'name' => 'Viewer', 'is_system' => false]);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_id' => Permission::where('code', 'requests.view')->value('id')]);
        $client = $this->as(User::factory()->create(['role_id' => $role->id]));
        $this->assertMaxQueries(1, fn () => $client->getJson('/api/staff/home')->assertOk()->assertJsonPath('next', null));
    }

    public function test_the_picture_is_the_first_uploaded_image_and_never_a_pdf_or_a_drive_link(): void
    {
        $as = $this->user('account_specialist');
        $r = $this->make('filed', $as);
        $this->photo($r, 'application/pdf');
        $this->photo($r, 'image/jpeg', 'drive');
        $first = $this->photo($r, 'image/png');
        $this->photo($r, 'image/jpeg');

        $this->next($as)->assertJsonPath('next.photo', $first);
    }

    public function test_the_warning_says_what_bos_does_not_agree_on(): void
    {
        $as = $this->user('account_specialist');
        $r = $this->make('filed', $as, ['pcs_claimed' => 10]);
        $cases = [
            ['no_match', 8, 'BOS shows 8 pcs returned, the claim is 10.'],
            ['no_match', null, 'BOS shows no returns on this DR, the claim is 10 pcs.'],
            ['no_data', null, 'BOS has no record of this DR yet.'],
            ['price_check', 10, 'A price in BOS is over the limit.'],
            ['pending', null, null],
            ['ok', 10, null],
        ];

        foreach ($cases as [$status, $pcs, $text]) {
            $r->forceFill(['erp_status' => $status, 'pcs_erp' => $pcs])->save();
            $this->next($as)->assertJsonPath('next.warning', $text);
        }
    }

    public function test_up_next_is_for_requests_view_only(): void
    {
        $this->getJson('/api/staff/home')->assertUnauthorized();

        $role = Role::create(['code' => 'nobody', 'name' => 'Nobody', 'is_system' => false]);
        $this->as(User::factory()->create(['role_id' => $role->id]))->getJson('/api/staff/home')->assertForbidden();
    }
}
