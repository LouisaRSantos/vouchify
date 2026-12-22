<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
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

/** The Audit logs screen (slice 23a): the shell, GET /api/logs and GET /api/logs/people. Read only, so no write route may exist. */
class LogListTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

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

    private function staff(string $role, string $name = 'Staff Person'): User
    {
        $user = User::factory()->create(['role_id' => Role::where('code', $role)->value('id'), 'name' => $name]);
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
        return $this->staff('admin', 'Ada Admin');
    }

    /** One activity_logs row at a time (the table's own created_at default is "now"). */
    private function log(string $action, string $at, string $actorType = 'user', ?int $actorId = null, ?array $meta = null): void
    {
        DB::table('activity_logs')->insert(['actor_type' => $actorType, 'actor_id' => $actorId, 'action' => $action, 'meta' => $meta ? json_encode($meta) : null, 'created_at' => $at]);
    }

    private function request(string $ticket = 'RTV-1-1'): int
    {
        $this->n++;
        $c = Customer::firstOrCreate(['email' => 'c@example.com'], ['name' => 'Maria Santos']);

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => $ticket, 'customer_id' => $c->id, 'dr_no' => "DR{$this->n}", 'customer_dr' => "DR{$this->n}", 'shopify_order_name' => 'CRS1',
            'dr_date' => '2026-12-01', 'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'), 'pcs_claimed' => 12,
            'source' => 'customer', 'stage' => 'filed',
        ]))->id;
    }

    private function event(int $request, string $action, string $at, string $actorType = 'staff', ?int $actorId = null, ?string $note = null, ?string $from = null, ?string $to = null): void
    {
        DB::table('request_events')->insert(['request_id' => $request, 'actor_type' => $actorType, 'actor_id' => $actorId, 'action' => $action,
            'from_stage' => $from, 'to_stage' => $to, 'note' => $note, 'created_at' => $at]);
    }

    private function list(string $query = '', ?User $user = null)
    {
        $user ??= $this->admin();

        return $this->assertMaxQueries(3, fn () => $this->acting($user)->getJson('/api/logs'.$query)->assertOk());
    }

    public function test_only_logs_view_opens_the_page_and_the_list(): void
    {
        $this->getJson('/api/logs')->assertUnauthorized();
        $this->get('/logs')->assertRedirect('/login');

        foreach (['logistics', 'account_specialist'] as $role) {
            $this->acting($this->staff($role))->getJson('/api/logs')->assertForbidden();
            $this->acting($this->staff($role))->getJson('/api/logs/people')->assertForbidden();
            $this->acting($this->staff($role))->get('/logs')->assertForbidden();
        }

        $this->acting($this->admin())->get('/logs')->assertOk()->assertSee('<main id="main"', false)->assertSee('data-k="logs"', false);
    }

    public function test_the_page_shell_costs_one_query_and_the_nav_says_audit_logs(): void
    {
        $admin = $this->admin();
        $admin->hasPermission('anything'); // warm the role cache

        $this->assertMaxQueries(1, fn () => $this->acting($admin)->get('/logs')->assertOk());
        $this->acting($admin)->getJson('/api/me')->assertJsonFragment(['key' => 'logs', 'label' => 'Audit logs']);
    }

    public function test_both_logs_are_one_list_newest_first_with_the_fields_the_screen_shows(): void
    {
        $admin = $this->admin();
        $as = $this->staff('account_specialist', 'Ana Specialist');
        $req = $this->request('RTV-100-200');
        $this->log('role.permission_changed', '2026-12-22 09:00:00', 'user', $admin->id, ['permission' => 'requests.approve', 'before' => false, 'after' => true]);
        $this->event($req, 'endorsed', '2026-12-22 10:00:00', 'staff', $as->id, 'Looks right', 'filed', 'endorsed');
        $this->log('setting.changed', '2026-12-21 08:00:00', 'system', null, ['key' => 'auto_approve_limit', 'before' => '0.00', 'after' => '500.00']);

        $r = $this->list()->json();

        $this->assertSame(3, $r['total']);
        $this->assertSame(['R-1', 'A-1', 'A-2'], array_column($r['rows'], 'entry'));

        [$ev, $role, $setting] = $r['rows'];
        $this->assertSame('R-1', $ev['entry']);
        $this->assertSame('Endorsed a request', $ev['action']);
        $this->assertSame(['id' => $req, 'ticket' => 'RTV-100-200'], $ev['request']);
        $this->assertSame(['type' => 'person', 'name' => 'Ana Specialist', 'role' => 'Account Specialist', 'email' => $as->email], $ev['who']);
        $this->assertSame('Looks right', $ev['note']);
        $this->assertSame([['Stage', 'filed', 'endorsed']], $ev['changes']);

        $this->assertSame('A-1', $role['entry']);
        $this->assertSame('Changed what a role can do', $role['action']);
        $this->assertNull($role['request']);
        $this->assertSame('Ada Admin', $role['who']['name']);
        $this->assertSame([['requests.approve', 'Off', 'On']], $role['changes']);
        $this->assertSame([], $role['details']); // the permission is the row of the table, not repeated

        $this->assertSame('system', $setting['who']['type']);
        $this->assertSame([['auto_approve_limit', '0.00', '500.00']], $setting['changes']);
        $this->assertStringStartsWith('2026-12-22T09:00:00', $role['at']);
    }

    public function test_every_action_gets_a_kind_and_an_unlisted_one_is_written_from_its_name(): void
    {
        $req = $this->request();
        foreach (['login' => 'users', 'login.failed' => 'users', 'logout' => 'users', 'user.created' => 'users', 'password.reset' => 'users', 'role.created' => 'roles',
            'setting.changed' => 'settings', 'settings.job_requested' => 'settings', 'customer.created' => 'system', 'item.sync_requested' => 'system',
            'issue_type.updated' => 'system', 'something.new_thing' => 'system'] as $action => $kind) {
            $this->log($action, '2026-12-22 09:00:00', 'system');
        }
        foreach (['filed' => 'requests', 'approved' => 'requests', 'erp_checked' => 'requests', 'code_created' => 'vouchers', 'code_used' => 'vouchers', 'emailed' => 'vouchers', 'email_resent' => 'vouchers'] as $action => $kind) {
            $this->event($req, $action, '2026-12-22 09:00:00');
        }

        $rows = $this->list()->json('rows');
        $by = collect($rows)->mapWithKeys(fn ($e) => [$e['entry'] => [$e['kind'], $e['action']]]);

        $this->assertSame('users', $by['A-1'][0]); // login
        $this->assertSame('users', $by['A-2'][0]); // login.failed
        $this->assertSame('users', $by['A-3'][0]);
        $this->assertSame('users', $by['A-4'][0]);
        $this->assertSame('users', $by['A-5'][0]);
        $this->assertSame('roles', $by['A-6'][0]);
        $this->assertSame('settings', $by['A-7'][0]);
        $this->assertSame('settings', $by['A-8'][0]);
        $this->assertSame('system', $by['A-9'][0]);
        $this->assertSame('system', $by['A-10'][0]);
        $this->assertSame('system', $by['A-11'][0]);
        $this->assertSame(['system', 'Something new thing'], $by['A-12']);
        $this->assertSame('requests', $by['R-1'][0]);
        $this->assertSame('requests', $by['R-2'][0]);
        $this->assertSame('requests', $by['R-3'][0]);
        $this->assertSame('vouchers', $by['R-4'][0]);
        $this->assertSame('vouchers', $by['R-5'][0]);
        $this->assertSame('vouchers', $by['R-6'][0]);
        $this->assertSame('vouchers', $by['R-7'][0]);
    }

    public function test_the_period_filter_and_its_default_of_30_days(): void
    {
        $this->log('setting.changed', '2026-12-22 08:00:00'); // today
        $this->log('setting.changed', '2026-12-17 08:00:00'); // 5 days ago
        $this->log('setting.changed', '2026-11-30 08:00:00'); // 22 days ago
        $this->log('setting.changed', '2026-10-01 08:00:00'); // long ago

        $this->assertSame(3, $this->list()->json('total')); // default: 30 days
        $this->assertSame(1, $this->list('?period=today')->json('total'));
        $this->assertSame(2, $this->list('?period=7')->json('total'));
        $this->assertSame(4, $this->list('?period=all')->json('total'));
        $this->assertSame(3, $this->list('?period=nonsense')->json('total'));
    }

    public function test_who_filters_people_the_system_and_one_person(): void
    {
        $admin = $this->admin();
        $as = $this->staff('account_specialist', 'Ana Specialist');
        $this->log('setting.changed', '2026-12-22 08:00:00', 'user', $admin->id);
        $this->log('setting.changed', '2026-12-22 08:01:00', 'user', $as->id);
        $this->log('login.failed', '2026-12-22 08:02:00', 'guest');
        $this->log('user.invite_sent', '2026-12-22 08:03:00', 'system');
        $this->event($this->request(), 'filed', '2026-12-22 08:04:00', 'customer', Customer::value('id'));

        $this->assertSame(5, $this->list()->json('total'));
        $this->assertSame(4, $this->list('?who=people')->json('total')); // people, a customer and someone not signed in
        $this->assertSame(1, $this->list('?who=system')->json('total'));
        $this->assertSame(1, $this->list("?who={$as->id}")->json('total'));
        $this->assertSame('Ana Specialist', $this->list("?who={$as->id}")->json('rows.0.who.name'));
        $this->assertSame(['type' => 'person', 'name' => 'Maria Santos', 'role' => 'Customer', 'email' => null], $this->list('?q=Maria')->json('rows.0.who'));
        $this->assertSame('guest', $this->list('?kind=users&who=people')->json('rows.0.who.type'));
    }

    public function test_search_finds_a_person_a_ticket_and_an_action_by_what_is_written_on_screen(): void
    {
        $admin = $this->admin();
        $req = $this->request('RTV-777-888');
        $this->log('setting.changed', '2026-12-22 08:00:00', 'user', $admin->id);
        $this->event($req, 'approved', '2026-12-22 09:00:00', 'staff', $admin->id);
        $this->log('item.sync_requested', '2026-12-22 10:00:00', 'user', $admin->id);

        $this->assertSame(3, $this->list('?q=ada')->json('total')); // the person
        $this->assertSame(1, $this->list('?q=777-888')->json('total')); // the ticket
        $this->assertSame('Approved a request', $this->list('?q=777')->json('rows.0.action'));
        $this->assertSame(1, $this->list('?q=Synced items')->json('total')); // the sentence, not the action name
        $this->assertSame(1, $this->list('?q=setting.changed')->json('total')); // the action name too
        $this->assertSame(0, $this->list('?q=nothing-like-this')->json('total'));
        $this->assertSame(0, $this->list('?q=100%25')->json('total')); // a LIKE wildcard is plain text
    }

    public function test_the_chips_count_every_filter_but_the_kind_and_the_kind_filters_the_rows(): void
    {
        $admin = $this->admin();
        $req = $this->request();
        $this->log('role.permission_changed', '2026-12-22 08:00:00', 'user', $admin->id);
        $this->log('setting.changed', '2026-12-22 08:01:00', 'user', $admin->id);
        $this->log('setting.changed', '2026-12-22 08:02:00', 'system');
        $this->event($req, 'filed', '2026-12-22 08:03:00');
        $this->event($req, 'code_created', '2026-12-22 08:04:00', 'system');

        $all = $this->list()->json();
        $this->assertSame(['requests' => 1, 'vouchers' => 1, 'users' => 0, 'roles' => 1, 'settings' => 2, 'system' => 0], $all['counts']);
        $this->assertSame(5, $all['total']);

        $s = $this->list('?kind=settings')->json();
        $this->assertSame(2, $s['total']);
        $this->assertCount(2, $s['rows']);
        $this->assertSame($all['counts'], $s['counts']); // the chips keep their numbers

        $people = $this->list('?kind=settings&who=people')->json();
        $this->assertSame(1, $people['total']);
        $this->assertSame(['requests' => 1, 'vouchers' => 0, 'users' => 0, 'roles' => 1, 'settings' => 1, 'system' => 0], $people['counts']);
        $this->assertSame(5, $this->list('?kind=bogus')->json('total')); // an unknown kind is no filter
    }

    public function test_the_four_totals_ignore_the_filters_and_sign_ins(): void
    {
        $admin = $this->admin();
        $req = $this->request();
        $this->log('setting.changed', '2026-12-22 08:00:00', 'user', $admin->id); // today, a person, an admin change
        $this->log('login', '2026-12-22 08:01:00', 'user', $admin->id); // not a change
        $this->log('login.failed', '2026-12-22 08:02:00', 'guest'); // not a change
        $this->event($req, 'erp_checked', '2026-12-22 08:03:00', 'system'); // today, the system
        $this->event($req, 'filed', '2026-12-22 08:04:00', 'customer', 1); // today, a person (not an admin change)
        $this->log('role.permission_changed', '2026-12-18 08:00:00', 'user', $admin->id); // in 7 days, not today
        $this->log('role.permission_changed', '2026-12-10 08:00:00', 'user', $admin->id); // older

        $expected = ['today' => 3, 'people' => 2, 'system' => 1, 'week' => 2];
        $this->assertSame($expected, $this->list()->json('totals'));
        $this->assertSame($expected, $this->list('?period=today&who=system&kind=roles&q=zzz')->json('totals'));
        $this->assertSame($expected, $this->list('?period=all')->json('totals'));
    }

    public function test_show_more_gives_fifty_more_rows(): void
    {
        for ($i = 0; $i < 120; $i++) {
            $this->log('setting.changed', Carbon::parse('2026-12-22 08:00:00')->addSeconds($i)->toDateTimeString());
        }

        $first = $this->list()->json();
        $this->assertCount(50, $first['rows']);
        $this->assertTrue($first['more']);
        $this->assertSame(120, $first['total']);
        $this->assertSame('A-120', $first['rows'][0]['entry']); // newest first

        $this->assertCount(100, $this->list('?per=100')->json('rows'));
        $last = $this->list('?per=150')->json();
        $this->assertCount(120, $last['rows']);
        $this->assertFalse($last['more']);
        $this->assertCount(120, $this->list('?per=9999')->json('rows')); // the cap is 500 rows, whatever is asked
    }

    public function test_the_who_list_is_two_queries_and_has_everyone_with_an_account(): void
    {
        $admin = $this->admin();
        $this->staff('logistics', 'Lena Logistics');
        User::factory()->create(['name' => 'Off Person', 'is_active' => false, 'role_id' => Role::where('code', 'logistics')->value('id')]);

        $r = $this->assertMaxQueries(2, fn () => $this->acting($admin)->getJson('/api/logs/people')->assertOk());

        $this->assertSame(['Ada Admin', 'Lena Logistics', 'Off Person'], array_column($r->json('people'), 'name'));
    }

    public function test_entries_can_not_be_changed_or_removed_through_any_route(): void
    {
        $admin = $this->admin();
        $this->log('setting.changed', '2026-12-22 08:00:00', 'user', $admin->id);

        foreach (['postJson', 'putJson', 'patchJson', 'deleteJson'] as $verb) {
            foreach (['/api/logs', '/api/logs/A-1', '/api/logs/people'] as $url) {
                $this->acting($admin)->{$verb}($url)->assertStatus(in_array($url, ['/api/logs', '/api/logs/people'], true) ? 405 : 404);
            }
        }
        $this->assertSame(1, DB::table('activity_logs')->count());
    }

    public function test_a_log_model_still_refuses_an_update_or_a_delete(): void
    {
        $this->log('setting.changed', '2026-12-22 08:00:00');
        $row = ActivityLog::first();

        $this->expectException(\LogicException::class);
        $row->update(['action' => 'x']);
    }
}
