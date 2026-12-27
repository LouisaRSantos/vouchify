<?php

namespace Tests\Feature;

use App\Jobs\CheckDrInErp;
use App\Jobs\SendRequestEmails;
use App\Mail\RequestMail;
use App\Models\Customer;
use App\Models\CustomerBosCode;
use App\Models\IssueType;
use App\Models\Role;
use App\Models\User;
use App\Models\VoucherRequest;
use App\Support\CacheWarmer;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A customer confirms a request the RA app started for them (docs/rules.md, RA). */
class RaConfirmTest extends TestCase
{
    use RefreshDatabase;

    private const DR = 'MADBDR0000037690';

    private User $as;

    private Customer $me;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-24 10:00:00');
        $this->withoutVite();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class, SettingSeeder::class]);
        Cache::flush();
        CacheWarmer::run();
        $this->as = User::factory()->create(['role_id' => Role::where('code', 'account_specialist')->value('id')]);
        Role::cached($this->as->role_id);
        $this->me = new Customer;
        $this->me->forceFill(['email' => 'maria@example.com', 'name' => 'MARIA SANTOS', 'is_active' => true, 'password' => 'secret-pass-1'])->save();
    }

    private function acting(Customer $c): static
    {
        app('auth')->forgetGuards();

        return $this->flushSession()->withSession(['login_customer_'.sha1(SessionGuard::class) => $c->id]);
    }

    private function type(string $code): int
    {
        return array_column(IssueType::cached(), 'id', 'code')[$code];
    }

    private function ra(): VoucherRequest
    {
        return VoucherRequest::unguarded(fn () => VoucherRequest::create(['ticket_no' => 'RTV-CRS45500-37690-RA', 'ra_no' => 'RA-1', 'customer_id' => $this->me->id,
            'dr_no' => self::DR, 'shopify_order_name' => 'CRS45500', 'dr_date' => '2026-12-18', 'issue_type_id' => $this->type('returned_breakages'), 'pcs_claimed' => 10,
            'source' => 'ra', 'stage' => 'filed']));
    }

    private function body(array $over = []): array
    {
        return ['dr_no' => self::DR, 'order_reference' => 'crs45500', 'issue_type_id' => $this->type('returned_breakages'), 'pcs_claimed' => 10,
            'account_specialist_id' => $this->as->id, 'notes' => '', ...$over];
    }

    private function confirm(VoucherRequest $r, array $over = [], ?Customer $who = null)
    {
        $acting = $this->acting($who ?? $this->me);
        $body = $this->body($over);

        return $this->assertMaxQueries(3, fn () => $acting->postJson("/api/my/requests/{$r->id}/confirm", $body));
    }

    /** BOS holds 10 pcs for the DR, under the customer's confirmed code. */
    private function bos(): void
    {
        Schema::connection('erp')->create('net_delivered', function (Blueprint $t) {
            foreach (['dr_no', 'dr_cust_no', 'dr_item_code', 'dr_ret_pcs', 'dr_ret_amount', 'dr_received_date'] as $c) {
                $t->string($c)->nullable();
            }
        });
        Schema::connection('bvap')->create('vw_items_dbase', function (Blueprint $t) {
            $t->string('i_bositemcode');
            $t->string('i_ebtitemdesc');
        });
        DB::connection('erp')->table('net_delivered')->insert(['dr_no' => self::DR, 'dr_cust_no' => 'C1', 'dr_item_code' => 'I1', 'dr_ret_pcs' => '10', 'dr_ret_amount' => '99.50', 'dr_received_date' => '2026-12-18']);
        CustomerBosCode::create(['customer_id' => $this->me->id, 'bos_cust_no' => 'C1', 'confirmed_at' => now()]);
    }

    public function test_an_unchanged_one_stays_an_ra_request_and_bos_approves_it_once_confirmed(): void
    {
        $this->bos();
        $r = $this->ra();
        (new CheckDrInErp)->handle();
        $this->assertSame(['ok', 'filed'], [$r->fresh()->erp_status, $r->fresh()->stage]); // untouched: never by the system

        $this->acting($this->me)->getJson("/api/my/requests/{$r->id}")->assertOk()->assertJsonPath('request.actions', ['confirm']);
        $this->confirm($r)->assertOk();
        $this->assertSame(['ra', 'pending', $this->as->id], [$r->fresh()->source, $r->fresh()->erp_status, $r->fresh()->account_specialist_id]);
        $this->confirm($r)->assertStatus(409); // once
        $this->acting($this->me)->getJson("/api/my/requests/{$r->id}")->assertOk()->assertJsonPath('request.actions', []);

        (new CheckDrInErp)->handle();
        $this->assertSame(['approved', '99.50'], [$r->fresh()->stage, (string) $r->fresh()->amount_approved]);
    }

    public function test_others_waits_for_the_specialist(): void
    {
        $this->bos();
        $r = $this->ra();

        $this->confirm($r, ['issue_type_id' => $this->type('others')])->assertStatus(422);
        $this->confirm($r, ['issue_type_id' => $this->type('others'), 'notes' => 'Wet box'])->assertOk();
        (new CheckDrInErp)->handle();

        $this->assertSame(['ra', 'filed', 'ok'], [$r->fresh()->source, $r->fresh()->stage, $r->fresh()->erp_status]);
    }

    public function test_a_changed_one_becomes_their_claim_and_takes_the_normal_path(): void
    {
        $this->bos();
        $r = $this->ra();

        $this->confirm($r, ['pcs_claimed' => 8], tap(new Customer, fn ($c) => $c->forceFill(['email' => 'b@x.com', 'name' => 'B', 'is_active' => true, 'password' => 'secret-pass-1'])->save()))->assertStatus(404);
        $this->confirm($r, ['pcs_claimed' => 8])->assertOk();
        (new CheckDrInErp)->handle();

        $r = $r->fresh();
        $this->assertSame(['customer', 'filed', 8, 'no_match'], [$r->source, $r->stage, $r->pcs_claimed, $r->erp_status]);
        $this->assertStringContainsString('Endorse it to Logistics', DB::table('request_events')->where('request_id', $r->id)->where('action', 'confirmed')->value('note'));

        app('auth')->forgetGuards();
        app('auth')->shouldUse('web'); // the customer's requests above made theirs the default
        $this->flushSession()->withSession(['login_web_'.sha1(SessionGuard::class) => $this->as->id])
            ->getJson("/api/requests/{$r->id}")->assertOk()->assertJsonPath('request.actions', ['endorse', 'return', 'edit']);

        Mail::fake();
        app()->call([new SendRequestEmails, 'handle']); // RA's own "filed" event is never mailed as theirs
        Mail::assertNothingSent();
    }

    private function staff(User $u): static
    {
        app('auth')->forgetGuards();
        app('auth')->shouldUse('web'); // a customer's request before this one made theirs the default

        return $this->flushSession()->withSession(['login_web_'.sha1(SessionGuard::class) => $u->id]);
    }

    public function test_the_specialist_asks_for_a_photo_and_the_customer_adds_it(): void
    {
        Mail::fake();
        Storage::fake('local');
        $r = $this->ra();
        $lg = User::factory()->create(['role_id' => Role::where('code', 'logistics')->value('id')]);
        Role::cached($lg->role_id);
        $mine = "/api/my/requests/{$r->id}";

        $this->staff($lg)->postJson("/api/requests/{$r->id}/ask-photo")->assertForbidden();
        $this->staff($this->as)->getJson("/api/requests/{$r->id}")->assertOk()->assertJsonPath('request.actions', ['approve', 'ask_photo']);
        $this->assertNotContains('photo', $this->acting($this->me)->getJson($mine)->json('request.actions'));
        $as = $this->staff($this->as);
        $this->assertMaxQueries(2, fn () => $as->postJson("/api/requests/{$r->id}/ask-photo")->assertOk());
        $this->staff($this->as)->postJson("/api/requests/{$r->id}/ask-photo")->assertStatus(409); // once a day

        app()->call([new SendRequestEmails, 'handle']);
        Mail::assertSent(RequestMail::class, 1);
        Mail::assertSent(RequestMail::class, fn (RequestMail $m) => $m->kind === 'photo' && $m->hasTo('maria@example.com')
            && $m->envelope()->subject === 'Please add a photo for RTV-CRS45500-37690-RA' && str_contains($m->render(), "/my-requests/{$r->id}"));
        $this->assertStringContainsString('needs a photo', json_encode($this->acting($this->me)->getJson('/api/notifications')->json()));

        $this->acting($this->me)->getJson($mine)->assertOk()->assertJsonPath('request.actions', ['confirm', 'photo']);
        $this->acting($this->me)->post("{$mine}/photos", ['file' => UploadedFile::fake()->createWithContent('eggs.jpg', "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9")], ['Accept' => 'application/json'])->assertStatus(201);
    }

    public function test_filing_that_dr_sends_them_to_it_instead(): void
    {
        $r = $this->ra();
        $acting = $this->acting($this->me);
        $this->assertMaxQueries(3, fn () => $acting->getJson('/api/my/file/options')->assertOk()->assertJsonPath('ra', [['id' => $r->id, 'dr' => self::DR]]));

        $claim = ['order_reference' => 'CRS45500', 'dr_no' => self::DR, 'dr_date' => '2026-12-18', 'issue_type_id' => $this->type('returned_breakages'),
            'pcs_claimed' => 10, 'account_specialist_id' => $this->as->id];
        $this->acting($this->me)->postJson('/api/my/requests', $claim)->assertStatus(422);
        $this->assertSame(1, VoucherRequest::count());

        $this->withoutExceptionHandling()->acting($this->me)->get("/my-requests/{$r->id}/confirm")->assertOk()->assertSee('Check and confirm');
    }
}
