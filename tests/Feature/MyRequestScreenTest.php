<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\IssueType;
use App\Models\Role;
use App\Models\User;
use App\Models\VoucherRequest;
use App\Support\CacheWarmer;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The customer's request screen (slice 31b): one own request, its history and proof, and nothing that is staff's. */
class MyRequestScreenTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class]);
        Cache::flush();
        CacheWarmer::run();
        Storage::fake('local');
    }

    private function customer(string $email = 'maria@example.com'): Customer
    {
        $c = new Customer;
        $c->forceFill(['email' => $email, 'name' => 'MARIA SANTOS', 'shopify_customer_id' => 'S'.++$this->n, 'is_active' => true, 'password' => 'secret-pass-1'])->save();

        return $c;
    }

    private function acting(Customer $c): static
    {
        app('auth')->forgetGuards();

        return $this->withSession(['login_customer_'.sha1(SessionGuard::class) => $c->id]);
    }

    private function req(Customer $c, array $over = []): VoucherRequest
    {
        $this->n++;

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-1-{$this->n}", 'customer_id' => $c->id, 'dr_no' => "MADBDR000000{$this->n}", 'customer_dr' => "MADBDR000000{$this->n}", 'shopify_order_name' => 'CRS1',
            'dr_date' => '2026-12-18', 'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'), 'pcs_claimed' => 5,
            'source' => 'customer', 'stage' => 'filed', ...$over,
        ]));
    }

    private function event(VoucherRequest $r, string $action, string $actor = 'staff', ?string $note = null): void
    {
        DB::table('request_events')->insert(['request_id' => $r->id, 'actor_type' => $actor, 'action' => $action, 'note' => $note, 'created_at' => now()]);
    }

    private function photo(VoucherRequest $r, string $name = 'tray.jpg'): int
    {
        Storage::disk('local')->put("proofs/{$r->id}/{$name}", 'JPEGDATA');

        return DB::table('request_photos')->insertGetId(['request_id' => $r->id, 'source' => 'upload', 'path' => "proofs/{$r->id}/{$name}", 'name' => $name, 'mime' => 'image/jpeg']);
    }

    private function show(Customer $c, VoucherRequest $r)
    {
        return $this->assertMaxQueries(2, fn () => $this->acting($c)->getJson("/api/my/requests/{$r->id}")->assertOk());
    }

    public function test_the_shell_is_one_query(): void
    {
        $c = $this->customer();
        $r = $this->req($c);

        $this->assertMaxQueries(1, fn () => $this->acting($c)->get("/my-requests/{$r->id}")->assertOk()->assertDontSee($r->ticket_no));
    }

    public function test_it_shows_the_request_in_two_queries(): void
    {
        $c = $this->customer();
        $as = User::factory()->create(['name' => 'Ana Reyes']);
        $r = $this->req($c, ['account_specialist_id' => $as->id, 'notes' => 'Two trays']);

        $j = $this->show($c, $r)->json();

        $this->assertEquals(['id' => $r->id, 'ticket' => $r->ticket_no, 'stage' => 'filed', 'specialist' => 'Ana', 'pcs' => 5, 'email' => 'maria@example.com', 'notes' => 'Two trays', 'issue' => 'Returned breakages'],
            array_intersect_key($j['request'], array_flip(['id', 'ticket', 'stage', 'specialist', 'pcs', 'email', 'notes', 'issue'])));
        $this->assertSame([], $j['request']['actions']);
    }

    public function test_the_position_stays_inside_their_own_requests(): void
    {
        $me = $this->customer();
        $other = $this->customer('other@example.com');
        $a = $this->req($me);
        $this->req($other);
        $this->req($me, ['source' => 'import']);
        $b = $this->req($me);
        $c = $this->req($me);
        $this->req($me)->delete();

        $this->assertSame(['newer' => $c->id, 'older' => $a->id, 'pos' => 2, 'total' => 3], $this->show($me, $b)->json('nav'));
        $this->assertSame(['newer' => null, 'older' => $b->id, 'pos' => 1, 'total' => 3], $this->show($me, $c)->json('nav'));
    }

    public function test_what_is_not_theirs_is_a_404_and_says_nothing_else(): void
    {
        $me = $this->customer();
        $other = $this->customer('other@example.com');
        $theirs = $this->req($other);
        $imported = $this->req($me, ['source' => 'import']);
        $gone = $this->req($me);
        $gone->delete();
        $photo = $this->photo($theirs);

        foreach ([$theirs, $imported, $gone] as $r) {
            $this->assertMaxQueries(2, fn () => $this->acting($me)->getJson("/api/my/requests/{$r->id}")->assertNotFound()->assertExactJson(['message' => 'That request was not found.']));
            $this->acting($me)->getJson("/api/my/requests/{$r->id}/history")->assertOk()->assertExactJson(['events' => []]);
            $this->acting($me)->getJson("/api/my/requests/{$r->id}/photos")->assertOk()->assertExactJson(['photos' => []]);
        }
        $this->assertMaxQueries(2, fn () => $this->acting($me)->getJson("/api/my/photos/{$photo}")->assertNotFound());
        $this->acting($me)->getJson('/api/my/requests/99999')->assertNotFound();
    }

    public function test_remarks_only_come_with_a_returned_or_closed_request(): void
    {
        $c = $this->customer();
        $returned = $this->req($c, ['stage' => 'returned', 'remarks' => 'Photo is blurry.']);
        $rejected = $this->req($c, ['stage' => 'rejected', 'remarks' => 'Not our delivery.']);
        $filed = $this->req($c, ['remarks' => 'Logistics note for the AS']);

        $this->assertSame('Photo is blurry.', $this->show($c, $returned)->json('request.remarks'));
        $this->assertSame('Not our delivery.', $this->show($c, $rejected)->json('request.remarks'));
        $this->assertNull($this->show($c, $filed)->json('request.remarks'));
    }

    public function test_the_flags_that_pick_the_egg_labels(): void
    {
        $c = $this->customer();
        $as = User::factory()->create();
        $auto = $this->req($c, ['stage' => 'approved', 'approved_at' => now(), 'amount_approved' => '50.00']); // the system approved it
        $logistics = $this->req($c, ['stage' => 'approved', 'approved_at' => now(), 'approved_by' => $as->id, 'endorsed_at' => now(), 'amount_approved' => '50.00']);
        $ra = $this->req($c, ['stage' => 'issued', 'source' => 'ra', 'approved_at' => now(), 'approved_by' => $as->id, 'amount_approved' => '50.00']);
        $open = $this->req($c);

        $flags = fn ($r) => [$this->show($c, $r)->json('request.auto'), $this->show($c, $r)->json('request.skipped')];

        $this->assertSame([true, false], $flags($auto));
        $this->assertSame([false, false], $flags($logistics));
        $this->assertSame([false, true], $flags($ra));
        $this->assertSame([false, false], $flags($open));
    }

    public function test_a_used_voucher_shows_the_order_and_never_the_code(): void
    {
        $c = $this->customer();
        $r = $this->req($c, ['stage' => 'used', 'amount_approved' => '120.00']);
        DB::table('vouchers')->insert(['request_id' => $r->id, 'customer_id' => $c->id, 'dr_no' => $r->dr_no, 'code' => 'MADSECRET1', 'amount' => '120.00', 'status' => 'used',
            'used_order_name' => '#1001', 'used_at' => '2026-12-20 10:00:00', 'created_at' => now(), 'updated_at' => now()]);

        $res = $this->show($c, $r);

        $res->assertJsonPath('request.used_order', '#1001')->assertJsonPath('request.amount_approved', '120.00');
        $this->assertStringNotContainsString('MADSECRET1', $res->getContent());
    }

    public function test_nothing_from_bos_or_staff_leaves_the_server(): void
    {
        $c = $this->customer();
        $as = User::factory()->create(['name' => 'Ana Reyes', 'email' => 'ana-private@example.com']);
        $r = $this->req($c, ['account_specialist_id' => $as->id, 'erp_status' => 'ok', 'amount_computed' => '99.00', 'pcs_erp' => 5, 'bos_cust_no' => 'C-123']);
        $this->event($r, 'erp_checked', 'system', 'Checked against BOS');
        $this->event($r, 'sent_back', 'staff', 'Logistics: check the DR');
        $this->photo($r);

        $json = $this->show($c, $r)->getContent().$this->acting($c)->getJson("/api/my/requests/{$r->id}/history")->getContent().$this->acting($c)->getJson("/api/my/requests/{$r->id}/photos")->getContent();

        foreach (['erp', 'bos', 'BOS', 'amount_computed', 'C-123', 'check', 'Reyes', 'ana-private', 'Logistics:', 'proofs/'] as $word) {
            $this->assertStringNotContainsString($word, $json, $word);
        }
    }

    public function test_the_history_is_worded_for_the_customer_and_hides_the_internal_events(): void
    {
        $c = $this->customer();
        $r = $this->req($c);
        $this->event($r, 'filed', 'customer', 'my own note');
        $this->event($r, 'erp_checked', 'system', 'Checked against BOS');
        $this->event($r, 'endorsed', 'staff', 'internal');
        $this->event($r, 'sent_back', 'staff', 'internal');
        $this->event($r, 'returned', 'staff', 'Photo is blurry.');
        $this->event($r, 'fixed', 'staff');
        $this->event($r, 'approved', 'system', 'Auto validated: the claim matches BOS.');
        $this->event($r, 'code_failed', 'system');
        $this->event($r, 'code_created', 'system');
        $this->event($r, 'emailed', 'system');
        $this->event($r, 'email_resent', 'staff');
        $this->event($r, 'code_used', 'system');
        $this->event($r, 'rejected', 'staff', 'Not our delivery.');

        $events = $this->assertMaxQueries(2, fn () => $this->acting($c)->getJson("/api/my/requests/{$r->id}/history")->assertOk())->json('events');

        $this->assertSame([
            ['filed', 'You', 'filed this request', null],
            ['endorsed', 'Your account specialist', 'checked this and sent it to Logistics', null],
            ['returned', 'Your account specialist', 'returned this for a fix', 'Photo is blurry.'],
            ['fixed', 'We', 'fixed this request and sent it again', null],
            ['approved', 'We', 'approved this', null],
            ['code_created', 'We', 'created your voucher', null],
            ['code_used', 'You', 'used your voucher', null],
            ['rejected', 'We', 'closed this request', 'Not our delivery.'],
        ], array_map(fn ($e) => [$e['action'], $e['who'], $e['what'], $e['note']], $events));
    }

    public function test_the_proof_is_listed_and_the_file_is_sent_inline(): void
    {
        $c = $this->customer();
        $r = $this->req($c);
        $id = $this->photo($r);

        $list = $this->assertMaxQueries(2, fn () => $this->acting($c)->getJson("/api/my/requests/{$r->id}/photos")->assertOk());
        $list->assertExactJson(['photos' => [['id' => $id, 'name' => 'tray.jpg', 'pdf' => false, 'url' => "/api/my/photos/{$id}"]]]);

        $file = $this->assertMaxQueries(2, fn () => $this->acting($c)->get("/api/my/photos/{$id}")->assertOk());
        $file->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('inline', $file->headers->get('Content-Disposition'));
    }

    public function test_staff_and_customers_cannot_use_each_others_routes(): void
    {
        $c = $this->customer();
        $r = $this->req($c);
        $id = $this->photo($r);
        $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

        foreach (["/api/my/requests/{$r->id}", "/api/my/requests/{$r->id}/history", "/api/my/requests/{$r->id}/photos", "/api/my/photos/{$id}"] as $url) {
            app('auth')->forgetGuards();
            $this->actingAs($admin)->getJson($url)->assertUnauthorized();
        }
        $this->actingAs($admin)->get("/my-requests/{$r->id}")->assertRedirect();

        app('auth')->forgetGuards();
        $this->flushSession();
        foreach (["/api/requests/{$r->id}", "/api/requests/{$r->id}/photos", "/api/photos/{$id}"] as $url) {
            $this->acting($c)->getJson($url)->assertUnauthorized();
        }
        $this->acting($c)->get("/requests/{$r->id}")->assertRedirect();
    }
}
