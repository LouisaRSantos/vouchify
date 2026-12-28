<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\VoucherRequest;
use App\Support\CacheWarmer;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The bell (slice 27a): GET /api/notifications, POST /api/notifications/read, the poll setting, and who has a bell. */
class NotificationTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class]);
        Carbon::setTestNow('2026-12-22 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
        Role::cached($user->role_id);

        return $user;
    }

    private function as(User $user): static
    {
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->fresh()->id]);
    }

    private function make(?User $as = null, array $over = []): VoucherRequest
    {
        $this->n++;
        $c = Customer::firstOrCreate(['email' => 'maria@example.com'], ['name' => 'MARIA SANTOS']);

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-{$this->n}-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "DR{$this->n}", 'customer_dr' => "DR{$this->n}",
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-18', 'issue_type_id' => IssueType::where('code', 'wrong_sku_delivered')->value('id'),
            'pcs_claimed' => 5, 'source' => 'customer', 'stage' => 'filed', 'account_specialist_id' => $as?->id, ...$over,
        ]));
    }

    private function event(VoucherRequest $r, string $action, string $type = 'staff', ?int $actor = null, ?string $note = null, ?array $meta = null, ?Carbon $at = null): int
    {
        $e = RequestEvent::record($r->id, $action, $type, $actor, null, null, $note, $meta);
        if ($at) {
            DB::table('request_events')->where('id', $e->id)->update(['created_at' => $at]);
        }

        return $e->id;
    }

    public function test_the_list_is_2_queries_and_the_read_is_2(): void
    {
        $as = $this->user('account_specialist');
        $r = $this->make($as);
        $this->event($r, 'filed', 'staff', $this->user('logistics')->id);
        $me = $this->as($as);

        $this->assertMaxQueries(3, fn () => $me->getJson('/api/notifications')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('unread', 1));
        $this->assertMaxQueries(2, fn () => $me->postJson('/api/notifications/read', ['all' => true])->assertOk());
    }

    public function test_the_poll_interval_is_30_seconds_until_the_setting_says_otherwise_and_a_cold_cache_stays_in_budget(): void
    {
        $me = $this->as($this->user('account_specialist'));
        $this->assertSame(30, $me->getJson('/api/notifications')->json('poll'));

        $admin = $this->as($this->user('admin'));
        foreach ([14, 601, 0, 'x'] as $bad) {
            $admin->putJson('/api/settings/notifications_poll_seconds', ['value' => $bad])->assertStatus(422);
        }
        $admin->putJson('/api/settings/notifications_poll_seconds', ['value' => 90])->assertOk()->assertJsonPath('value', 90);
        $this->assertSame(90, Setting::find('notifications_poll_seconds')->value);

        $this->assertSame(90, $this->as($this->user('account_specialist'))->getJson('/api/notifications')->json('poll'));
        $this->artisan('vouchify:set-setting', ['key' => 'notifications_poll_seconds', 'value' => '45'])->assertSuccessful();
        $this->artisan('vouchify:set-setting', ['key' => 'notifications_poll_seconds', 'value' => '5'])->assertFailed();

        Cache::forget('settings:editable');
        $fresh = $this->as($this->user('account_specialist'));
        Cache::forget('settings:editable');
        $this->assertMaxQueries(3, fn () => $fresh->getJson('/api/notifications')->assertOk()->assertJsonPath('poll', 45));
    }

    public function test_each_kind_has_its_own_words(): void
    {
        $as = $this->user('account_specialist');
        $lg = $this->user('logistics')->id;
        $a = $this->make($as);
        $b = $this->make(null, ['source' => 'ra']);
        $this->event($a, 'filed', 'staff', $lg);
        $this->event($a, 'fixed', 'staff', $lg);
        $this->event($a, 'sent_back', 'staff', $lg, 'Pieces do not match.');
        $this->event($a, 'approved', 'staff', $lg, null, ['amount' => '1240.00']);
        $this->event($b, 'filed', 'system');
        $this->event($this->make($as), 'approved', 'system', null, 'Auto validated', ['amount' => '360.00']);

        $items = $this->as($as)->getJson('/api/notifications')->assertOk()->json('items');
        $this->assertSame(6, count($items));
        // newest first
        $this->assertSame(['RTV-3-3 was auto validated', 'New from RA: MARIA SANTOS', 'RTV-1-1 was approved', 'Logistics returned RTV-1-1', 'MARIA SANTOS fixed RTV-1-1', 'New request from MARIA SANTOS'], array_column($items, 'title'));
        $this->assertSame(['MARIA SANTOS · ₱360.00', 'RTV-2-2 · 5 pcs', 'MARIA SANTOS · ₱1,240.00', 'Pieces do not match.', '5 pcs, wrong sku delivered', 'RTV-1-1 · 5 pcs, wrong sku delivered'], array_column($items, 'sub'));
        $this->assertSame(['', '', 'g', 'w', '', ''], array_column($items, 'tone'));
        $this->assertSame($a->id, $items[2]['request_id']);
    }

    public function test_a_persons_own_actions_and_events_nobody_hears_are_left_out(): void
    {
        $as = $this->user('account_specialist');
        $r = $this->make($as);
        $this->event($r, 'filed', 'staff', $as->id);        // they filed it themselves
        $this->event($r, 'approved', 'staff', $as->id);     // they approved it themselves (an RA request)
        $this->event($r, 'endorsed', 'staff', $this->user('logistics')->id); // Logistics' list, not this one
        $this->event($r, 'code_created', 'system');
        $this->event($r, 'emailed', 'system');

        $this->as($as)->getJson('/api/notifications')->assertOk()->assertJsonPath('items', [])->assertJsonPath('unread', 0);
    }

    public function test_only_requests_the_person_may_see(): void
    {
        $as = $this->user('account_specialist');
        $other = $this->user('account_specialist');
        $lg = $this->user('logistics')->id;
        $this->event($this->make($other), 'filed', 'staff', $lg);                 // another AS's request
        $this->event($this->make(null, ['source' => 'ra']), 'filed', 'system');  // unassigned RA: every AS hears it
        $this->event($this->make(null), 'filed', 'staff', $lg);                  // unassigned, not RA: nobody
        $mine = $this->make($as, ['deleted_at' => now()]);                        // a deleted request
        $this->event($mine, 'filed', 'staff', $lg);

        $titles = array_column($this->as($as)->getJson('/api/notifications')->json('items'), 'title');
        $this->assertSame(['New from RA: MARIA SANTOS'], $titles);
    }

    public function test_six_days_and_the_newest_twenty(): void
    {
        $as = $this->user('account_specialist');
        $lg = $this->user('logistics')->id;
        $r = $this->make($as);
        $this->event($r, 'fixed', 'staff', $lg, null, null, now()->subDays(7)); // too old
        for ($i = 0; $i < 22; $i++) {
            $this->event($r, 'fixed', 'staff', $lg, null, null, now()->subHours($i));
        }

        $items = $this->as($as)->getJson('/api/notifications')->json('items');
        $this->assertCount(20, $items);
        $this->assertSame(20, $this->as($as)->getJson('/api/notifications')->json('unread'));
    }

    public function test_mark_all_read_and_mark_one_read(): void
    {
        $as = $this->user('account_specialist');
        $lg = $this->user('logistics')->id;
        $r = $this->make($as);
        $first = $this->event($r, 'filed', 'staff', $lg, null, null, now()->subHours(3));
        $second = $this->event($r, 'fixed', 'staff', $lg, null, null, now()->subHours(2));

        $me = $this->as($as);
        $this->assertSame(2, $me->getJson('/api/notifications')->json('unread'));

        $me->postJson('/api/notifications/read', ['id' => $first])->assertOk();
        $json = $this->as($as)->getJson('/api/notifications')->json();
        $this->assertSame(1, $json['unread']);
        $this->assertSame([false, true], array_column(array_reverse($json['items']), 'unread')); // the first is read, the second is not

        $this->as($as)->postJson('/api/notifications/read', ['all' => true])->assertOk();
        $this->assertSame(0, $this->as($as)->getJson('/api/notifications')->json('unread'));
        $this->assertNull(User::find($as->id)->notes_read_ids);

        // a new event after "all read" is unread again
        Carbon::setTestNow(now()->addMinute());
        $this->event($r, 'sent_back', 'staff', $lg);
        $this->assertSame(1, $this->as($as)->getJson('/api/notifications')->json('unread'));
        $this->assertSame($second, $json['items'][0]['id']);
    }

    public function test_the_list_of_single_reads_keeps_the_newest_fifty(): void
    {
        $as = $this->user('account_specialist');
        $me = $this->as($as);
        foreach (range(1, 55) as $id) {
            $this->as($as)->postJson('/api/notifications/read', ['id' => $id])->assertOk();
        }
        $ids = json_decode(User::find($as->id)->notes_read_ids, true);
        $this->assertCount(50, $ids);
        $this->assertSame(55, end($ids));

        $me->postJson('/api/notifications/read', [])->assertStatus(422);
        $me->postJson('/api/notifications/read', ['id' => 0])->assertStatus(422);
    }

    public function test_who_has_a_bell(): void
    {
        foreach (['account_specialist', 'logistics', 'admin'] as $role) {
            $this->assertTrue($this->as($this->user($role))->getJson('/api/me')->json('bell'), $role);
        }
    }

    public function test_the_admin_hears_the_union_without_ra_starts_and_approvals(): void
    {
        $admin = $this->user('admin');
        $as = $this->user('account_specialist');
        $lg = $this->user('logistics')->id;
        $a = $this->make($as);                                              // any request: the admin sees every one
        $this->event($a, 'filed', 'staff', $as->id);                        // new request
        $this->event($a, 'fixed', 'staff', $as->id);
        $this->event($a, 'sent_back', 'staff', $lg, 'Pieces do not match.');
        $b = $this->make($this->user('account_specialist'), ['stage' => 'endorsed']);
        $this->event($b, 'endorsed', 'staff', $as->id);                     // waiting for a DR check
        $c = $this->make($as, ['stage' => 'filed']);
        $this->event($c, 'endorsed', 'staff', $as->id);                     // sent back since: went back for a fix

        // not heard
        $this->event($this->make(null, ['source' => 'ra']), 'filed', 'system');                        // an RA start
        $this->event($a, 'approved', 'staff', $lg, null, ['amount' => '100.00']);                       // an approval
        $this->event($a, 'approved', 'system', null, 'Auto validated', ['amount' => '100.00']);         // auto validated
        $this->event($this->make($as, ['stage' => 'issued']), 'endorsed', 'staff', $as->id);          // endorsed, approved since
        $this->event($this->make($as, ['stage' => 'rejected']), 'endorsed', 'staff', $as->id);         // closed
        $this->event($a, 'code_created', 'system');
        $this->event($a, 'filed', 'staff', $admin->id);                                                 // its own action
        $this->event($a, 'fixed', 'staff', $admin->id);

        $me = $this->as($admin);
        $items = $this->assertMaxQueries(3, fn () => $me->getJson('/api/notifications')->assertOk()->json('items'));
        $this->assertSame(
            ['RTV-3-3 went back for a fix', 'Ready for a DR check', 'Logistics returned RTV-1-1', 'MARIA SANTOS fixed RTV-1-1', 'New request from MARIA SANTOS'],
            array_column($items, 'title'),
        );
        $this->assertSame(5, $this->as($admin)->getJson('/api/notifications')->json('unread'));
    }

    public function test_the_admin_hears_only_the_latest_endorsement_of_a_request(): void
    {
        $as = $this->user('account_specialist');
        $r = $this->make($as, ['stage' => 'endorsed']);
        $this->event($r, 'endorsed', 'staff', $as->id, null, null, now()->subHours(2));
        $newest = $this->event($r, 'endorsed', 'staff', $as->id, null, null, now()->subHour());

        $this->assertSame([$newest], array_column($this->as($this->user('admin'))->getJson('/api/notifications')->json('items'), 'id'));
    }

    public function test_logistics_hears_an_endorsement_in_words_that_follow_the_stage(): void
    {
        $lg = $this->user('logistics');
        $as = $this->user('account_specialist');
        $other = $this->user('account_specialist');
        // every request, not only one account specialist's
        foreach ([['endorsed', $as], ['approved', $as], ['issued', $other], ['used', $other], ['filed', $as], ['returned', $as]] as [$stage, $owner]) {
            $this->event($this->make($owner, ['stage' => $stage, 'endorsed_by' => $as->id]), 'endorsed', 'staff', $as->id);
        }
        $this->event($this->make($as, ['stage' => 'rejected']), 'endorsed', 'staff', $as->id); // closed: nothing is left to do
        $this->event($this->make($as, ['stage' => 'covered']), 'endorsed', 'staff', $as->id);

        $me = $this->as($lg);
        $items = $this->assertMaxQueries(3, fn () => $me->getJson('/api/notifications')->assertOk()->json('items'));
        $this->assertSame(['RTV-6-6 went back for a fix', 'RTV-5-5 went back for a fix', 'RTV-4-4 is approved', 'RTV-3-3 is approved', 'RTV-2-2 is approved', 'Ready for a DR check'], array_column($items, 'title'));
        $this->assertSame(['', '', 'g', 'g', 'g', ''], array_column($items, 'tone'));
        $this->assertSame('RTV-1-1 · MARIA SANTOS · 5 pcs, wrong sku delivered', $items[5]['sub']);
        $this->assertSame(6, $this->as($lg)->getJson('/api/notifications')->json('unread'));
    }

    public function test_logistics_hears_only_the_latest_endorsement_of_a_request(): void
    {
        $as = $this->user('account_specialist');
        $r = $this->make($as, ['stage' => 'endorsed']);
        $this->event($r, 'endorsed', 'staff', $as->id, null, null, now()->subHours(3));
        $this->event($r, 'sent_back', 'staff', $this->user('logistics')->id, null, null, now()->subHours(2));
        $newest = $this->event($r, 'endorsed', 'staff', $as->id, null, null, now()->subHour());

        $items = $this->as($this->user('logistics'))->getJson('/api/notifications')->json('items');
        $this->assertSame([$newest], array_column($items, 'id'));
    }

    public function test_logistics_does_not_hear_what_the_account_specialist_hears(): void
    {
        $as = $this->user('account_specialist');
        $r = $this->make($as);
        foreach (['filed', 'fixed', 'sent_back', 'approved'] as $action) {
            $this->event($r, $action, 'staff', $as->id);
        }
        $this->event($this->make(null, ['source' => 'ra']), 'filed', 'system');
        $lg = $this->user('logistics');
        $this->event($r, 'endorsed', 'staff', $lg->id); // never one it did itself

        $this->as($lg)->getJson('/api/notifications')->assertOk()->assertJsonPath('items', [])->assertJsonPath('unread', 0);
    }

    public function test_the_account_specialist_does_not_hear_endorsements(): void
    {
        $as = $this->user('account_specialist');
        $this->event($this->make($as, ['stage' => 'endorsed']), 'endorsed', 'staff', $this->user('account_specialist')->id);

        $this->as($as)->getJson('/api/notifications')->assertOk()->assertJsonPath('items', []);
    }

    public function test_a_custom_role_gets_the_list_its_permissions_describe(): void
    {
        $role = Role::create(['code' => 'checker', 'name' => 'Checker', 'is_system' => false]);
        $perm = fn (string $code) => DB::table('permissions')->where('code', $code)->value('id');
        foreach (['requests.view', 'requests.every', 'requests.approve'] as $code) {
            DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_id' => $perm($code)]);
        }
        $user = User::factory()->create(['role_id' => $role->id]);
        Role::forgetCache($role->id);
        Role::cached($role->id);

        $this->assertTrue($this->as($user)->getJson('/api/me')->json('bell'));
    }

    public function test_a_signed_out_person_is_refused(): void
    {
        $this->getJson('/api/notifications')->assertUnauthorized();
        $this->postJson('/api/notifications/read', ['all' => true])->assertUnauthorized();
    }

    // ---------- the customer's bell (slice 35) ----------

    private function cust(string $email = 'maria@example.com'): Customer
    {
        $c = Customer::where('email', $email)->first() ?? new Customer;
        $c->forceFill(['email' => $email, 'name' => 'MARIA SANTOS', 'shopify_customer_id' => 'S'.$email, 'is_active' => true, 'password' => 'secret-pass-1'])->save();

        return $c;
    }

    private function asCustomer(Customer $c): static
    {
        app('auth')->forgetGuards();
        CacheWarmer::run();

        return $this->withSession(['login_customer_'.sha1(SessionGuard::class) => $c->id]);
    }

    private function ofCustomer(Customer $c, array $over = []): VoucherRequest
    {
        return $this->make(null, ['customer_id' => $c->id, ...$over]);
    }

    private function voucherFor(VoucherRequest $r, array $v = []): void
    {
        DB::table('vouchers')->insert(['request_id' => $r->id, 'customer_id' => $r->customer_id, 'dr_no' => $r->dr_no, 'code' => "MAD00000{$r->id}",
            'amount' => '1240.50', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(), ...$v]);
    }

    public function test_a_customer_hears_its_own_requests_in_its_own_words_in_2_queries(): void
    {
        $c = $this->cust();
        $as = $this->user('account_specialist')->id;
        $lg = $this->user('logistics')->id;

        $this->event($a = $this->ofCustomer($c), 'filed', 'staff', $as);                                             // started for them
        $this->event($this->ofCustomer($c, ['stage' => 'returned']), 'returned', 'staff', $as, 'Add a photo of the tray.');
        $this->event($this->ofCustomer($c), 'returned', 'staff', $as, 'Old remarks');                                // fixed since
        $this->event($this->ofCustomer($c, ['stage' => 'endorsed']), 'endorsed', 'staff', $as);
        $this->event($this->ofCustomer($c, ['stage' => 'issued']), 'endorsed', 'staff', $as);
        $this->event($this->ofCustomer($c, ['stage' => 'filed']), 'endorsed', 'staff', $as);                         // sent back since
        $this->voucherFor($v = $this->ofCustomer($c, ['stage' => 'issued']));
        $this->event($v, 'code_created', 'system');
        $this->voucherFor($u = $this->ofCustomer($c, ['stage' => 'used']), ['status' => 'used', 'used_order_name' => '#1062']);
        $this->event($u, 'code_created', 'system');
        $this->event($u, 'code_used', 'system', null, null, ['code' => $code = "MAD00000{$u->id}", 'amount' => '1240.50', 'order' => '#1062']);
        $this->event($this->ofCustomer($c, ['stage' => 'rejected']), 'rejected', 'staff', $lg, 'We cannot find this delivery record.');
        $this->event($this->ofCustomer($c, ['stage' => 'covered']), 'covered', 'system', null, 'Covered by RTV-OTHER: same DR.');

        $me = $this->asCustomer($c);
        $items = $this->assertMaxQueries(2, fn () => $me->getJson('/api/notifications')->assertOk()->assertJsonPath('unread', 11)->json('items'));
        $t = fn (int $i) => VoucherRequest::find($items[$i]['request_id'])->ticket_no;

        $this->assertSame([
            "{$t(0)} was closed", "{$t(1)} was closed", 'Voucher used on order #1062', 'Your ₱1,240.50 voucher is ready', 'Your ₱1,240.50 voucher is ready',
            "{$t(5)} passed the first check", "{$t(6)} passed the first check", "{$t(7)} passed the first check",
            "{$t(8)} was returned to you", "{$t(9)} needs a fix", "We started {$t(10)} for you",
        ], array_column(array_slice($items, 0, 11), 'title'));
        $this->assertSame([
            'Another request covers this delivery.', 'We cannot find this delivery record.', "₱1,240.50, {$code}", 'You’ve used this one.', 'Crack your egg to get the code.',
            'It needs another look before Logistics.', 'Logistics approved it too.', 'Logistics is checking the delivery record.',
            'You’ve already sent it again.', 'Add a photo of the tray.', "5 pcs, wrong sku delivered on {$a->dr_no}. Nothing for you to do.",
        ], array_column(array_slice($items, 0, 11), 'sub'));
        $this->assertSame(['open', 'open', 'open', 'open', 'crack', 'open', 'open', 'open', 'open', 'open', 'open'], array_column(array_slice($items, 0, 11), 'action'));
        $this->assertSame(['', 'w', '', 'g', 'g', '', '', '', '', 'w', ''], array_column(array_slice($items, 0, 11), 'tone'));
        // nothing from BOS or staff: only these keys, and no internal note (the cover's note names another request)
        $this->assertSame(['id', 'request_id', 'at', 'unread', 'tone', 'icon', 'title', 'sub', 'action'], array_keys($items[0]));
        $this->assertStringNotContainsString('RTV-OTHER', json_encode($items));
    }

    public function test_an_ra_request_asks_the_customer_to_confirm_only_while_they_can(): void
    {
        $c = $this->cust();
        foreach ([[], ['ra_confirmed_at' => now()], ['stage' => 'approved']] as $with) {
            $this->event($this->ofCustomer($c, $with + ['source' => 'ra', 'stage' => 'filed']), 'filed', 'system');
        }

        $subs = array_column($this->asCustomer($c)->getJson('/api/notifications')->assertOk()->json('items'), 'sub'); // newest first

        $this->assertStringEndsWith('Nothing for you to do.', $subs[0]);
        $this->assertStringEndsWith('Nothing for you to do.', $subs[1]);
        $this->assertStringEndsWith('Please check the details and confirm.', $subs[2]);
    }

    public function test_a_customer_hears_nothing_of_others_imports_deletions_its_own_actions_or_staff_only_events(): void
    {
        $c = $this->cust();
        $other = $this->cust('juan@example.com');
        $as = $this->user('account_specialist')->id;
        $mine = $this->ofCustomer($c);

        $this->event($this->ofCustomer($other), 'filed', 'staff', $as);                          // another customer's
        $this->event($this->ofCustomer($c, ['source' => 'import']), 'filed', 'system');          // imported
        $gone = $this->ofCustomer($c);
        $this->event($gone, 'filed', 'staff', $as);
        $gone->delete();                                                                         // deleted
        $this->event($mine, 'filed', 'customer', $c->id);                                        // its own filing (slice 33)
        $this->event($mine, 'fixed', 'customer', $c->id);                                        // its own fix
        foreach (['approved', 'fixed', 'sent_back', 'erp_checked', 'emailed', 'code_failed', 'reopened', 'imported'] as $quiet) {
            $this->event($mine, $quiet, 'staff', $as);
        }
        $this->event($mine, 'endorsed', 'staff', $as);
        $this->event($mine, 'endorsed', 'staff', $as);                                           // endorsed again: one notice

        $items = $this->asCustomer($c)->getJson('/api/notifications')->assertOk()->json('items');
        $this->assertSame(["{$mine->ticket_no} passed the first check"], array_column($items, 'title'));
    }

    public function test_a_customer_marks_read_on_its_own_row_in_2_queries(): void
    {
        $c = $this->cust();
        $staff = $this->user('account_specialist');
        $one = $this->event($r = $this->ofCustomer($c), 'filed', 'staff', $staff->id);
        $this->event($r, 'returned', 'staff', $staff->id, 'Fix it.');

        $me = $this->asCustomer($c);
        $this->assertMaxQueries(2, fn () => $me->postJson('/api/notifications/read', ['id' => $one])->assertOk());
        $this->assertSame([$one], json_decode(DB::table('customers')->where('id', $c->id)->value('notes_read_ids'), true));
        $this->assertSame(1, $this->asCustomer($c)->getJson('/api/notifications')->json('unread'));

        $this->assertMaxQueries(2, fn () => $this->asCustomer($c)->postJson('/api/notifications/read', ['all' => true])->assertOk());
        $this->assertNotNull(DB::table('customers')->where('id', $c->id)->value('notes_read_at'));
        $this->assertSame(0, $this->asCustomer($c)->getJson('/api/notifications')->json('unread'));
        $this->assertNull(DB::table('users')->where('id', $staff->id)->value('notes_read_at')); // a customer id never touches `users`
    }

    public function test_a_customer_has_a_bell_while_the_customer_role_may_see_requests(): void
    {
        $c = $this->cust();
        $this->event($this->ofCustomer($c), 'filed', 'staff', $this->user('account_specialist')->id);
        $this->assertTrue($this->asCustomer($c)->getJson('/api/me')->json('bell'));

        DB::table('role_permissions')->where('role_id', Role::customerId())
            ->whereIn('permission_id', DB::table('permissions')->where('code', 'requests.view')->pluck('id'))->delete();
        Role::forgetCache();
        $me = $this->asCustomer($c);
        $this->assertFalse($me->getJson('/api/me')->json('bell'));
        $this->assertMaxQueries(1, fn () => $this->asCustomer($c)->getJson('/api/notifications')->assertOk()->assertJsonPath('items', [])); // no events query
    }
}
