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
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The API logs screen (slice 24b): the shell, GET /api/api-logs and GET /api/api-logs/{id}. Read only, so no write route may exist. */
class ApiLogListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class]);
        Carbon::setTestNow('2026-12-22 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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

    private function admin(): User
    {
        return $this->staff('admin');
    }

    /** One api_logs row, written the way `ApiLog::record` does. */
    private function logged(string $system, string $call, string $at, bool $ok = true, ?int $status = null, int $ms = 100, ?int $request = null, ?array $sent = null, ?array $got = null, string $endpoint = 'POST /x'): int
    {
        return DB::table('api_logs')->insertGetId(['system' => $system, 'call' => $call, 'endpoint' => $endpoint, 'status_code' => $status, 'duration_ms' => $ms, 'ok' => $ok,
            'request_id' => $request, 'request' => $sent ? json_encode($sent) : null, 'response' => $got ? json_encode($got) : null, 'created_at' => $at]);
    }

    private function request(string $ticket = 'RTV-1-1'): int
    {
        $c = Customer::firstOrCreate(['email' => 'c@example.com'], ['name' => 'Maria Santos']);

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => $ticket, 'customer_id' => $c->id, 'dr_no' => 'DR1', 'customer_dr' => 'DR1', 'shopify_order_name' => 'CRS1',
            'dr_date' => '2026-12-01', 'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'), 'pcs_claimed' => 12,
            'source' => 'customer', 'stage' => 'filed',
        ]))->id;
    }

    private function list(string $query = '')
    {
        $admin = $this->admin();

        return $this->assertMaxQueries(3, fn () => $this->acting($admin)->getJson('/api/api-logs'.$query)->assertOk());
    }

    public function test_only_api_view_opens_the_page_and_both_routes(): void
    {
        $id = $this->logged('shopify', 'Find voucher code', '2026-12-22 11:00:00', status: 200);
        $this->getJson('/api/api-logs')->assertUnauthorized();
        $this->get('/api-logs')->assertRedirect('/login');

        foreach (['logistics', 'account_specialist'] as $role) {
            $this->acting($this->staff($role))->getJson('/api/api-logs')->assertForbidden();
            $this->acting($this->staff($role))->getJson("/api/api-logs/{$id}")->assertForbidden();
            $this->acting($this->staff($role))->get('/api-logs')->assertForbidden();
        }

        $this->acting($this->admin())->get('/api-logs')->assertOk()->assertSee('<main id="main"', false)->assertSee('data-k="api"', false);
    }

    public function test_the_shell_costs_one_query_and_the_nav_says_api_logs(): void
    {
        $admin = $this->admin();
        $admin->hasPermission('anything'); // warm the role cache

        $this->assertMaxQueries(1, fn () => $this->acting($admin)->get('/api-logs')->assertOk());
        $this->acting($admin)->getJson('/api/me')->assertJsonFragment(['key' => 'api', 'label' => 'API logs', 'group' => 'System', 'icon' => 'api', 'url' => '/api-logs']);
    }

    public function test_the_list_is_newest_first_with_the_fields_the_screen_shows(): void
    {
        $req = $this->request('RTV-100-200');
        $this->logged('erp', 'Check DR', '2026-12-22 09:00:00', ms: 18);
        $this->logged('shopify', 'Create voucher', '2026-12-22 10:00:00', status: 200, ms: 512, request: $req);
        $this->logged('email', 'Send voucher email', '2026-12-22 10:00:00', request: $req);

        $r = $this->list()->json();

        $this->assertSame(3, $r['total']);
        $this->assertSame(['Send voucher email', 'Create voucher', 'Check DR'], array_column($r['rows'], 'call')); // the same second: the newer id first
        $this->assertSame(['id' => $req, 'ticket' => 'RTV-100-200'], $r['rows'][1]['request']);
        $this->assertSame([200, 512, true, 'shopify'], [$r['rows'][1]['code'], $r['rows'][1]['ms'], $r['rows'][1]['ok'], $r['rows'][1]['system']]);
        $this->assertNull($r['rows'][2]['request']);
        $this->assertNull($r['rows'][2]['code']); // the ERP and email have no HTTP status
        $this->assertFalse($r['more']);
        $this->assertArrayNotHasKey('request_json', $r['rows'][0]); // what was sent is only in the drawer
    }

    public function test_totals_cover_the_last_24_hours_whatever_the_period_and_chips_follow_the_period(): void
    {
        $this->logged('shopify', 'A', '2026-12-22 11:00:00', status: 200, ms: 100);
        $this->logged('shopify', 'B', '2026-12-22 10:00:00', ok: false, status: 429, ms: 300);
        $this->logged('erp', 'C', '2026-12-21 13:00:00', ms: 200); // 23 hours ago: still in the 24 hours
        $this->logged('email', 'D', '2026-12-21 11:00:00', ms: 9999); // 25 hours ago
        $this->logged('email', 'E', '2026-12-10 11:00:00', ok: false); // 12 days ago

        $r = $this->list('?period=1')->json();
        $this->assertSame(['calls' => 3, 'failed' => 1, 'avg_ms' => 200], $r['totals']);
        $this->assertSame(['all' => 3, 'shopify' => 2, 'erp' => 1, 'email' => 0, 'google' => 0, 'err' => 1], $r['counts']);

        $r = $this->list()->json(); // the default is the last 7 days
        $this->assertSame(['calls' => 3, 'failed' => 1, 'avg_ms' => 200], $r['totals']);
        $this->assertSame(['all' => 4, 'shopify' => 2, 'erp' => 1, 'email' => 1, 'google' => 0, 'err' => 1], $r['counts']);

        $r = $this->list('?period=30')->json();
        $this->assertSame(['all' => 5, 'shopify' => 2, 'erp' => 1, 'email' => 2, 'google' => 0, 'err' => 2], $r['counts']);
        $this->assertSame(3, $r['totals']['calls']);
        $this->assertSame(5, $this->list('?period=all')->json('total'));
    }

    public function test_a_chip_filters_the_rows_but_not_the_other_chips(): void
    {
        $this->logged('shopify', 'A', '2026-12-22 11:00:00', status: 200);
        $this->logged('shopify', 'B', '2026-12-22 10:00:00', ok: false, status: 200); // a 200 with userErrors
        $this->logged('erp', 'C', '2026-12-22 09:00:00', ok: false);
        $this->logged('email', 'D', '2026-12-22 08:00:00');

        $r = $this->list('?system=err')->json();
        $this->assertSame(['B', 'C'], array_column($r['rows'], 'call'));
        $this->assertSame(2, $r['total']);
        $this->assertSame(4, $r['counts']['all']);

        $this->assertSame(['A', 'B'], array_column($this->list('?system=shopify')->json('rows'), 'call'));
        $this->assertSame(['D'], array_column($this->list('?system=email')->json('rows'), 'call'));
        $this->assertSame(4, $this->list('?system=bogus')->json('total')); // an unknown chip is All
    }

    public function test_search_finds_a_call_an_endpoint_a_ticket_and_the_code_that_was_sent(): void
    {
        $req = $this->request('RTV-45500-37690');
        $this->logged('shopify', 'Create voucher', '2026-12-22 11:00:00', status: 200, request: $req, sent: ['code' => 'MAD004902']);
        $this->logged('shopify', 'Find voucher code', '2026-12-22 10:00:00', status: 200, sent: ['code' => 'DDS024662'], endpoint: 'POST /admin/graphql.json · Find voucher code');
        $this->logged('erp', 'Check DR', '2026-12-22 09:00:00', endpoint: 'SELECT net_delivered');

        $this->assertSame(['Create voucher'], array_column($this->list('?q=MAD004902')->json('rows'), 'call'));
        $this->assertSame(['Create voucher'], array_column($this->list('?q=37690')->json('rows'), 'call')); // the ticket number
        $this->assertSame(['Check DR'], array_column($this->list('?q=net_delivered')->json('rows'), 'call'));
        $this->assertSame(['Create voucher', 'Find voucher code'], array_column($this->list('?q=voucher')->json('rows'), 'call'));
        $this->assertSame(0, $this->list('?q=%25')->json('total')); // a % is a letter, not a wildcard
        $this->assertSame(['all' => 1, 'shopify' => 1, 'erp' => 0, 'email' => 0, 'google' => 0, 'err' => 0], $this->list('?q=MAD004902')->json('counts'));
    }

    public function test_the_page_is_100_rows_then_show_50_more_up_to_500(): void
    {
        $rows = [];
        for ($i = 0; $i < 160; $i++) {
            $rows[] = ['system' => 'erp', 'call' => "Call {$i}", 'endpoint' => 'x', 'duration_ms' => 1, 'ok' => true, 'created_at' => Carbon::now()->subMinutes($i)->toDateTimeString()];
        }
        DB::table('api_logs')->insert($rows);

        $r = $this->list()->json();
        $this->assertSame([100, true, 160, 50], [count($r['rows']), $r['more'], $r['total'], $r['step']]);

        $r = $this->list('?per=150')->json();
        $this->assertSame([150, true], [count($r['rows']), $r['more']]);
        $this->assertSame([160, false], [count($this->list('?per=999')->json('rows')), $this->list('?per=999')->json('more')]);
    }

    public function test_one_call_opens_with_what_was_sent_and_received_in_2_queries(): void
    {
        $req = $this->request('RTV-1-2');
        $id = $this->logged('shopify', 'Create voucher', '2026-12-22 11:00:00', ok: false, status: 200, ms: 380, request: $req,
            sent: ['d' => ['code' => 'MAD004902']], got: ['discountCodeBasicCreate' => ['userErrors' => [['message' => 'invalid customer ids']]]]);

        $admin = $this->admin();
        $r = $this->assertMaxQueries(2, fn () => $this->acting($admin)->getJson("/api/api-logs/{$id}")->assertOk())->json();

        $this->assertSame(['Create voucher', 'shopify', 380, false, 200], [$r['call'], $r['system'], $r['ms'], $r['ok'], $r['code']]);
        $this->assertSame(['id' => $req, 'ticket' => 'RTV-1-2'], $r['request']);
        $this->assertSame(['d' => ['code' => 'MAD004902']], $r['sent']);
        $this->assertSame('invalid customer ids', $r['received']['discountCodeBasicCreate']['userErrors'][0]['message']);
        $this->assertTrue($r['user_errors']);

        $ok = $this->logged('erp', 'Check DR', '2026-12-22 11:00:00');
        $r = $this->acting($this->admin())->getJson("/api/api-logs/{$ok}")->assertOk()->json();
        $this->assertSame([null, null, false], [$r['sent'], $r['received'], $r['user_errors']]);
        $this->assertNull($r['request']);

        $failed = $this->logged('shopify', 'X', '2026-12-22 11:00:00', ok: false, status: 429, got: ['http' => 429]);
        $this->assertFalse($this->acting($this->admin())->getJson("/api/api-logs/{$failed}")->json('user_errors')); // only a failed 200 with userErrors
    }

    public function test_an_unknown_call_is_a_404_after_2_queries(): void
    {
        $admin = $this->admin();

        $this->assertMaxQueries(2, fn () => $this->acting($admin)->getJson('/api/api-logs/999')->assertNotFound());
    }

    public function test_the_log_can_not_be_changed_or_removed_through_any_route(): void
    {
        $admin = $this->admin();
        $id = $this->logged('erp', 'Check DR', '2026-12-22 08:00:00');

        foreach (['postJson', 'putJson', 'patchJson', 'deleteJson'] as $verb) {
            foreach (['/api/api-logs', "/api/api-logs/{$id}"] as $url) {
                $this->acting($admin)->{$verb}($url)->assertStatus(405);
            }
        }
        $this->assertSame(1, DB::table('api_logs')->count());
    }

    public function test_api_view_is_listed_on_the_roles_screen_and_belongs_to_admin_only(): void
    {
        $this->assertSame(['admin'], DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->where('permissions.code', 'api.view')->pluck('roles.code')->all());

        $r = $this->acting($this->admin())->getJson('/api/roles')->assertOk();
        $this->assertContains('api', collect($r->json('groups'))->flatMap(fn ($g) => $g['pages'])->pluck('key')->all());
    }

    public function test_the_bos_order_api_card_follows_the_server_settings_and_never_sends_them(): void
    {
        $me = $this->acting($this->admin());
        $me->getJson('/api/api-logs')->assertOk()->assertJsonPath('bos_api', false);

        config(['services.azure_ra' => ['url' => 'https://bos.example.com', 'key' => 'sample-key']]);
        $this->assertStringNotContainsString('sample-key', $me->getJson('/api/api-logs')->assertOk()->assertJsonPath('bos_api', true)->getContent());
    }
}
