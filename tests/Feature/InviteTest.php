<?php

namespace Tests\Feature;

use App\Jobs\SendInvites;
use App\Mail\InviteMail;
use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Support\SettingRules;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/** Invite by email (slice 21b-1): the API flags, the SendInvites job, the public set-password link and invite_valid_days. */
class InviteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        config(['app.url' => 'http://vouchify.test']);
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function roleId(string $code): int
    {
        return Role::where('code', $code)->value('id');
    }

    private function as(string $role, ?User &$who = null): static
    {
        $who = User::factory()->create(['role_id' => $this->roleId($role)]);
        Role::cached($who->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $who->id]);
    }

    /** Someone invited and waiting for the mail: no password, a request queued. */
    private function invited(array $attributes = []): User
    {
        $u = User::factory()->create(['email' => 'new@example.com', 'name' => 'Nia New', 'role_id' => $this->roleId('logistics'), ...$attributes]);
        DB::table('users')->where('id', $u->id)->update(['password' => null, 'invite_requested_at' => now()->subMinute()]);

        return $u->fresh();
    }

    /** Run the job and return the link it mailed. */
    private function mailedLink(): string
    {
        Mail::fake();
        (new SendInvites)->handle();
        $link = null;
        Mail::assertSent(InviteMail::class, function (InviteMail $m) use (&$link) {
            $link = $m->link;

            return true;
        });

        return $link;
    }

    private function tokenOf(string $link): string
    {
        return basename($link);
    }

    // ---- the API flags ----

    public function test_adding_with_an_invite_saves_no_password_and_queues_the_mail_in_3_queries(): void
    {
        $admin = $this->as('admin');
        $logistics = $this->roleId('logistics');

        $r = $this->assertMaxQueries(3, fn () => $admin->postJson('/api/users', [
            'name' => 'Nia New', 'email' => 'Nia@Example.com', 'role_id' => $logistics, 'invite' => true,
        ])->assertCreated());

        $r->assertJsonPath('item.invited', true)->assertJsonPath('item.invite_queued', true);
        $u = User::where('email', 'nia@example.com')->first();
        $this->assertNull($u->password);
        $this->assertNotNull($u->invite_requested_at);
        $this->assertNull($u->invite_token_hash);
        $this->assertTrue(ActivityLog::where('action', 'user.created')->sole()->meta['invite']);
        Mail::fake();
        $admin->getJson('/api/users')->assertJsonFragment(['email' => 'nia@example.com', 'invited' => true, 'invite_queued' => true]);
        $this->assertStringNotContainsString('password', json_encode($admin->getJson('/api/users')->json('items')));
    }

    public function test_without_an_invite_the_password_is_still_required(): void
    {
        $this->as('admin')->postJson('/api/users', ['name' => 'X', 'email' => 'x@example.com', 'role_id' => $this->roleId('logistics')])
            ->assertStatus(422)->assertJsonPath('message', 'Enter a password.');
        $this->assertDatabaseMissing('users', ['email' => 'x@example.com']);
    }

    public function test_a_reset_link_keeps_the_old_password_and_replaces_the_old_link_in_3_queries(): void
    {
        $admin = $this->as('admin');
        $p = User::factory()->create(['role_id' => $this->roleId('logistics'), 'password' => 'old-password-1']);
        DB::table('users')->where('id', $p->id)->update(['invite_token_hash' => str_repeat('a', 64), 'invite_expires_at' => now()->addDay()]);
        $oldHash = $p->fresh()->password;

        $this->assertMaxQueries(3, fn () => $admin->patchJson("/api/users/{$p->id}", ['invite' => true])->assertOk());

        $p->refresh();
        $this->assertSame($oldHash, $p->password); // still works until a new one is set
        $this->assertNull($p->invite_token_hash); // the old link stops working at once
        $this->assertNull($p->invite_expires_at);
        $this->assertNotNull($p->invite_requested_at);
        $log = ActivityLog::where('action', 'user.updated')->sole();
        $this->assertTrue((bool) $log->meta['invite_requested']);
        $this->assertFalse((bool) $log->meta['password_changed']);
    }

    public function test_sending_an_invite_needs_users_add_to_add_and_users_edit_to_resend(): void
    {
        $logistics = $this->roleId('logistics');
        $body = ['name' => 'Nia New', 'email' => 'nia@example.com', 'role_id' => $logistics, 'invite' => true];
        $holding = function (string ...$codes) {
            $role = Role::create(['code' => 'r'.count(Role::all()).implode('', $codes), 'name' => 'Custom '.implode(',', $codes).uniqid(), 'is_system' => false]);
            $ids = DB::table('permissions')->whereIn('code', $codes)->pluck('id');
            DB::table('role_permissions')->insert($ids->map(fn ($id) => ['role_id' => $role->id, 'permission_id' => $id])->all());
            $who = User::factory()->create(['role_id' => $role->id]);
            Role::cached($who->role_id);
            app('auth')->forgetGuards();

            return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $who->id]);
        };
        $target = User::factory()->create(['role_id' => $logistics]);

        $holding('users.view')->postJson('/api/users', $body)->assertForbidden();
        $holding('users.view')->patchJson("/api/users/{$target->id}", ['invite' => true])->assertForbidden();

        $holding('users.view', 'users.add')->postJson('/api/users', $body)->assertCreated();
        $holding('users.view', 'users.add')->patchJson("/api/users/{$target->id}", ['invite' => true])->assertForbidden();

        $holding('users.view', 'users.edit')->postJson('/api/users', ['email' => 'other@example.com'] + $body)->assertForbidden();
        $holding('users.view', 'users.edit')->patchJson("/api/users/{$target->id}", ['invite' => true])->assertOk();
        $this->assertNotNull($target->fresh()->invite_requested_at);
    }

    // ---- the job ----

    public function test_the_job_mails_a_working_link_once_and_stores_only_its_hash(): void
    {
        $u = $this->invited();

        $link = $this->mailedLink();

        $this->assertStringStartsWith('http://vouchify.test/invite/', $link);
        $token = $this->tokenOf($link);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $u->refresh();
        $this->assertSame(hash('sha256', $token), $u->invite_token_hash);
        $this->assertNull($u->invite_requested_at);
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $u->invite_expires_at->timestamp, 5);
        $log = ActivityLog::where('action', 'user.invite_sent')->sole();
        $this->assertSame('system', $log->actor_type);
        $this->assertStringNotContainsString($token, json_encode($log->meta));
        Mail::assertSent(InviteMail::class, fn (InviteMail $m) => $m->hasTo('new@example.com') && ! $m->hasPassword && $m->role === 'Logistics');
        $api = DB::table('api_logs')->sole(); // slice 24a: the address, never the link or token
        $this->assertSame(['email', 'Send invite email', '{"to":"new@example.com","kind":"invite"}'], [$api->system, $api->call, $api->request]);
        $this->assertStringNotContainsString($token, $api->request.$api->response);

        // a second run has nothing to send
        Mail::fake();
        (new SendInvites)->handle();
        Mail::assertNothingSent();
    }

    public function test_the_link_lasts_as_many_days_as_the_setting_says_when_it_is_sent(): void
    {
        $u = $this->invited();
        Setting::updateOrCreate(['key' => 'invite_valid_days'], ['value' => 2]);
        SettingRules::forget();

        $this->mailedLink();

        $this->assertEqualsWithDelta(now()->addDays(2)->timestamp, $u->fresh()->invite_expires_at->timestamp, 5);
    }

    public function test_someone_who_has_a_password_gets_the_reset_wording_and_a_turned_off_person_gets_nothing(): void
    {
        $p = User::factory()->create(['role_id' => $this->roleId('logistics'), 'invite_requested_at' => now()->subMinute()]);
        $off = $this->invited(['email' => 'off@example.com', 'is_active' => false]);

        Mail::fake();
        (new SendInvites)->handle();

        Mail::assertSent(InviteMail::class, fn (InviteMail $m) => $m->hasTo($p->email) && $m->hasPassword);
        Mail::assertNotSent(InviteMail::class, fn (InviteMail $m) => $m->hasTo('off@example.com'));
        $this->assertNotNull($off->fresh()->invite_requested_at);
    }

    public function test_a_failed_send_is_tried_again_after_15_minutes_and_dropped_after_5_attempts(): void
    {
        $u = $this->invited();
        Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp down'));

        (new SendInvites)->handle();
        $this->assertSame(1, $u->fresh()->invite_attempts);
        $this->assertEqualsWithDelta(now()->addMinutes(15)->timestamp, $u->fresh()->invite_requested_at->timestamp, 5);

        (new SendInvites)->handle(); // too soon: not tried
        $this->assertSame(1, $u->fresh()->invite_attempts);

        for ($i = 0; $i < 4; $i++) {
            $this->travel(16)->minutes();
            (new SendInvites)->handle();
        }

        $u->refresh();
        $this->assertNull($u->invite_requested_at);
        $this->assertNull($u->invite_token_hash);
        $log = ActivityLog::where('action', 'user.invite_failed')->sole();
        $this->assertSame(5, $log->meta['attempts']);
        $this->assertStringContainsString('smtp down', $log->meta['error']);
    }

    // ---- the public page ----

    public function test_the_page_is_a_shell_with_no_queries_and_the_link_is_checked_in_1(): void
    {
        $this->invited();
        $token = $this->tokenOf($this->mailedLink());

        $html = $this->assertMaxQueries(0, fn () => $this->get("/invite/{$token}")->assertOk()->assertSee('x-data="setPassword"', false)->getContent());
        $this->assertStringNotContainsString('Nia', $html);
        $this->assertStringNotContainsString($token.'"', str_replace('/invite/'.$token, '', $html));

        $this->assertMaxQueries(1, fn () => $this->getJson("/api/invite/{$token}")->assertOk());
        $this->get('/invite/not-a-token')->assertNotFound();
    }

    public function test_setting_the_password_signs_the_person_in_and_the_link_works_once_in_3_queries(): void
    {
        $u = $this->invited();
        $token = $this->tokenOf($this->mailedLink());

        $r = $this->assertMaxQueries(3, fn () => $this->postJson("/api/invite/{$token}", ['password' => 'a-good-pass-1', 'password_confirmation' => 'a-good-pass-1'])->assertOk());

        $r->assertJsonPath('redirect', url('/home'));
        $u->refresh();
        $this->assertTrue(Hash::check('a-good-pass-1', $u->password));
        $this->assertNull($u->invite_token_hash);
        $this->assertNull($u->invite_expires_at);
        $this->assertNotNull($u->last_login_at);
        $this->assertAuthenticatedAs($u);
        $log = ActivityLog::where('action', 'user.password_set')->sole();
        $this->assertFalse($log->meta['had_password']);
        $this->assertStringNotContainsString('a-good-pass-1', json_encode($log->meta));

        // the link is spent
        $this->getJson("/api/invite/{$token}")->assertStatus(410);
        $this->postJson("/api/invite/{$token}", ['password' => 'another-pass-2', 'password_confirmation' => 'another-pass-2'])->assertStatus(410);
        $this->assertTrue(Hash::check('a-good-pass-1', $u->fresh()->password));
    }

    public function test_a_reset_link_replaces_an_existing_password(): void
    {
        $p = User::factory()->create(['role_id' => $this->roleId('logistics'), 'password' => 'old-password-1', 'invite_requested_at' => now()->subMinute()]);
        $token = $this->tokenOf($this->mailedLink());

        $this->postJson("/api/invite/{$token}", ['password' => 'new-password-2', 'password_confirmation' => 'new-password-2'])->assertOk();

        $this->assertTrue(Hash::check('new-password-2', $p->fresh()->password));
        $this->assertFalse(Hash::check('old-password-1', $p->fresh()->password));
        $this->assertTrue(ActivityLog::where('action', 'user.password_set')->sole()->meta['had_password']);
    }

    public function test_a_short_or_mismatched_password_is_refused_and_the_link_stays_good(): void
    {
        $u = $this->invited();
        $token = $this->tokenOf($this->mailedLink());

        $this->postJson("/api/invite/{$token}", ['password' => 'short', 'password_confirmation' => 'short'])->assertStatus(422);
        $this->postJson("/api/invite/{$token}", ['password' => 'long-enough-1', 'password_confirmation' => 'different-1'])
            ->assertStatus(422)->assertJsonPath('errors.password.0', 'The two passwords do not match.');

        $this->assertNull($u->fresh()->password);
        $this->getJson("/api/invite/{$token}")->assertOk();
        $this->assertGuest();
    }

    public function test_an_expired_unknown_or_turned_off_link_all_get_the_same_answer(): void
    {
        $u = $this->invited();
        $token = $this->tokenOf($this->mailedLink());
        $good = ['password' => 'long-enough-1', 'password_confirmation' => 'long-enough-1'];

        $this->getJson('/api/invite/'.str_repeat('0', 64))->assertStatus(410)->assertJsonPath('message', 'This link has expired or was already used. Ask an admin for a new one.');

        DB::table('users')->where('id', $u->id)->update(['is_active' => false]);
        $this->getJson("/api/invite/{$token}")->assertStatus(410);
        $this->postJson("/api/invite/{$token}", $good)->assertStatus(410);

        DB::table('users')->where('id', $u->id)->update(['is_active' => true]);
        $this->travel(8)->days();
        $this->getJson("/api/invite/{$token}")->assertStatus(410);
        $this->postJson("/api/invite/{$token}", $good)->assertStatus(410);
        $this->assertNull($u->fresh()->password);
        $this->assertGuest();
    }

    public function test_the_public_routes_are_limited_to_10_a_minute(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->getJson('/api/invite/'.str_repeat('1', 64))->assertStatus(410);
        }

        $this->getJson('/api/invite/'.str_repeat('1', 64))->assertStatus(429);
    }

    // ---- signing in ----

    public function test_someone_with_no_password_cannot_sign_in_with_one(): void
    {
        $this->invited();

        foreach (['', 'anything', 'password'] as $try) {
            $this->postJson('/login', ['email' => 'new@example.com', 'password' => $try])->assertStatus(422);
        }
        $this->assertGuest();
    }

    public function test_an_invited_person_can_use_continue_with_google_before_setting_a_password(): void
    {
        config(['services.google.client_id' => 'test-id', 'services.google.client_secret' => 'test-secret']);
        $u = $this->invited();
        $account = (new GoogleUser)->map(['id' => 'g-1', 'name' => 'Nia', 'email' => 'new@example.com']);
        $account->user = ['email' => 'new@example.com', 'email_verified' => true];
        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->andReturn($account);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $this->get('/auth/google/callback')->assertRedirect();

        $this->assertAuthenticatedAs($u);
        $this->assertNull($u->fresh()->password);
    }

    // ---- the setting ----

    public function test_invite_valid_days_is_a_setting_from_1_to_60_with_a_default_of_7(): void
    {
        $admin = $this->as('admin');
        $this->assertSame(7, $admin->getJson('/api/settings')->json('settings.invite_valid_days'));

        foreach (['0', '61', 'x', '-3', '2.5'] as $bad) {
            $admin->putJson('/api/settings/invite_valid_days', ['value' => $bad])->assertStatus(422);
        }
        $this->assertMaxQueries(3, fn () => $admin->putJson('/api/settings/invite_valid_days', ['value' => 14])->assertOk()->assertJsonPath('value', 14));

        $this->assertSame(14, Setting::find('invite_valid_days')->value);
        $this->artisan('vouchify:set-setting', ['key' => 'invite_valid_days', 'value' => '30'])->assertSuccessful();
        $this->artisan('vouchify:set-setting', ['key' => 'invite_valid_days', 'value' => '0'])->assertFailed();
        $this->assertSame(30, Setting::find('invite_valid_days')->value);
    }
}
