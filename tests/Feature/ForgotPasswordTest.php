<?php

namespace Tests\Feature;

use App\Mail\PasswordCodeMail;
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
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Forgot password (slice 21c-1): the emailed 6-digit code, its four settings and the no-signal answers. */
class ForgotPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'brand-new-pass';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed(RoleAndPermissionSeeder::class);
        Mail::fake();
    }

    private function person(array $attributes = []): User
    {
        return User::factory()->create(['email' => 'nia@example.com', 'password' => 'old-password-1', 'role_id' => Role::where('code', 'logistics')->value('id'), ...$attributes]);
    }

    private function set(string $key, mixed $value): void
    {
        Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        SettingRules::forget();
    }

    /** Ask for a code and return it, as read from the mail. */
    private function code(string $email = 'nia@example.com'): string
    {
        $this->postJson('/api/forgot', ['email' => $email])->assertOk();
        $sent = Mail::sent(PasswordCodeMail::class);
        $this->assertNotEmpty($sent, 'no mail was sent');

        return $sent->last()->code;
    }

    private function reset(string $code, array $with = []): TestResponse
    {
        return $this->postJson('/api/forgot/reset', ['email' => 'nia@example.com', 'code' => $code, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD, ...$with]);
    }

    public function test_the_pages_are_shells_with_no_queries_and_sign_in_links_to_forgot(): void
    {
        // one page: the sign-in card holds all three panels, and the address says which one is shown first
        $this->assertMaxQueries(0, fn () => $this->get('/forgot')->assertOk()->assertSee('<title>Forgot password · Vouchify</title>', false)->assertSee("card('forgot')", false)->assertSee('x-data="forgot"', false));
        $this->assertMaxQueries(0, fn () => $this->get('/login')->assertOk()->assertSee("card('login')", false)->assertSee('Forgot password?')->assertSee(url('/forgot'), false)->assertSee('x-data="forgot"', false));
    }

    public function test_someone_signed_in_is_sent_home_from_the_forgot_page(): void
    {
        $u = $this->person();

        $this->actingAs($u)->get('/forgot')->assertRedirect();
    }

    public function test_a_known_email_gets_one_mail_and_the_code_is_stored_only_as_a_hash(): void
    {
        $this->person();

        $r = $this->assertMaxQueries(3, fn () => $this->postJson('/api/forgot', ['email' => 'Nia@Example.com ']));
        $r->assertOk()->assertJson(['ok' => true, 'wait' => 60, 'minutes' => 10]);

        Mail::assertSent(PasswordCodeMail::class, 1);
        $mail = Mail::sent(PasswordCodeMail::class)->first();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $mail->code);
        $this->assertSame(10, $mail->minutes);
        $this->assertTrue($mail->hasTo('nia@example.com'));

        $row = DB::table('users')->where('email', 'nia@example.com')->first();
        $this->assertSame(hash_hmac('sha256', 'nia@example.com|'.$mail->code, config('app.key')), $row->reset_code_hash);
        $this->assertStringNotContainsString($mail->code, json_encode($row));
        $log = ActivityLog::where('action', 'password.code_requested')->first();
        $this->assertSame('guest', $log->actor_type);
        $this->assertStringNotContainsString($mail->code, json_encode($log->toArray()));
    }

    public function test_unknown_and_turned_off_emails_get_the_same_answer_and_no_mail(): void
    {
        $this->person(['email' => 'off@example.com', 'is_active' => false]);

        $known = $this->postJson('/api/forgot', ['email' => 'nobody@example.com']);
        $off = $this->assertMaxQueries(3, fn () => $this->postJson('/api/forgot', ['email' => 'off@example.com']));

        $known->assertOk()->assertExactJson(['ok' => true, 'wait' => 60, 'minutes' => 10]);
        $off->assertOk()->assertExactJson(['ok' => true, 'wait' => 60, 'minutes' => 10]);
        Mail::assertNothingSent();
        $this->assertSame(0, ActivityLog::where('action', 'like', 'password.%')->count());
    }

    public function test_a_bad_email_is_refused(): void
    {
        $this->postJson('/api/forgot', ['email' => 'nope'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->postJson('/api/forgot', [])->assertStatus(422);
    }

    public function test_the_right_code_sets_the_password_and_nobody_is_signed_in(): void
    {
        $u = $this->person();
        $code = $this->code();

        $r = $this->assertMaxQueries(3, fn () => $this->reset($code));

        $r->assertOk()->assertJson(['redirect' => url('/login?e=password_changed')]);
        $this->assertGuest();
        $u->refresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $u->password));
        $this->assertFalse(Hash::check('old-password-1', $u->password));
        $row = DB::table('users')->where('id', $u->id)->first();
        $this->assertNull($row->reset_code_hash);
        $this->assertNull($row->reset_code_at);
        $this->assertSame('password.reset', ActivityLog::where('subject_id', $u->id)->latest('id')->value('action'));

        // the new password signs in
        $this->postJson('/login', ['email' => 'nia@example.com', 'password' => self::NEW_PASSWORD])->assertOk()->assertJsonPath('redirect', route('home'));
    }

    public function test_a_code_works_once(): void
    {
        $this->person();
        $code = $this->code();

        $this->reset($code)->assertOk();
        $this->reset($code, ['password' => 'another-pass-9', 'password_confirmation' => 'another-pass-9'])->assertStatus(422);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, User::where('email', 'nia@example.com')->value('password')));
    }

    public function test_a_wrong_code_is_refused_costs_a_try_and_the_message_is_the_same_for_an_unknown_email(): void
    {
        $u = $this->person();
        $code = $this->code();
        $wrong = $code === '000000' ? '111111' : '000000';

        $r = $this->assertMaxQueries(3, fn () => $this->reset($wrong));
        $r->assertStatus(422)->assertJsonPath('message', 'That code is wrong or has expired. Check it, or ask for a new one.');
        $this->assertSame(1, (int) DB::table('users')->where('id', $u->id)->value('reset_attempts'));
        $this->assertTrue(Hash::check('old-password-1', $u->fresh()->password));

        $this->reset($wrong, ['email' => 'nobody@example.com'])->assertStatus(422)->assertJsonPath('message', 'That code is wrong or has expired. Check it, or ask for a new one.');
    }

    public function test_too_many_wrong_tries_lock_the_code_even_for_the_right_one(): void
    {
        $this->person();
        $code = $this->code();
        $wrong = $code === '000000' ? '111111' : '000000';

        foreach (range(1, 5) as $i) {
            $this->reset($wrong)->assertStatus(422);
        }
        $this->reset($code)->assertStatus(422);
        $this->assertTrue(Hash::check('old-password-1', User::where('email', 'nia@example.com')->value('password')));
    }

    public function test_the_tries_are_a_setting(): void
    {
        $this->person();
        $this->set('reset_code_tries', 2);
        $code = $this->code();
        $wrong = $code === '000000' ? '111111' : '000000';

        $this->reset($wrong)->assertStatus(422);
        $this->reset($wrong)->assertStatus(422);
        $this->reset($code)->assertStatus(422);
    }

    public function test_a_code_expires_after_the_set_minutes(): void
    {
        $this->person();
        $code = $this->code();

        $this->travel(9)->minutes();
        $inTime = $this->code();
        $this->travel(11)->minutes();
        $this->reset($inTime)->assertStatus(422);

        $this->set('reset_code_minutes', 30);
        $this->set('reset_resend_seconds', 0);
        $fresh = $this->code();
        $this->travel(25)->minutes();
        $this->reset($fresh)->assertOk();
    }

    public function test_a_new_code_replaces_the_old_one_and_resets_the_tries(): void
    {
        $u = $this->person();
        $this->set('reset_resend_seconds', 0);
        $first = $this->code();
        $wrong = $first === '000000' ? '111111' : '000000';
        $this->reset($wrong)->assertStatus(422);

        $second = $this->code();
        $this->assertSame(0, (int) DB::table('users')->where('id', $u->id)->value('reset_attempts'));
        if ($second !== $first) {
            $this->reset($first)->assertStatus(422);
        }
        $this->reset($second)->assertOk();
    }

    public function test_a_short_or_unmatched_password_is_refused_and_the_code_stays_usable(): void
    {
        $this->person();
        $code = $this->code();

        $this->reset($code, ['password' => 'short', 'password_confirmation' => 'short'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->reset($code, ['password_confirmation' => 'different-pass'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->reset('12345')->assertStatus(422)->assertJsonValidationErrors('code');
        $this->assertSame(0, (int) DB::table('users')->where('email', 'nia@example.com')->value('reset_attempts'));

        $this->reset($code)->assertOk();
    }

    public function test_one_email_waits_between_codes_and_has_an_hourly_cap(): void
    {
        $this->person();

        $this->postJson('/api/forgot', ['email' => 'nia@example.com'])->assertOk();
        $this->postJson('/api/forgot', ['email' => 'nia@example.com'])->assertOk()->assertJson(['wait' => 60]);
        Mail::assertSent(PasswordCodeMail::class, 1);

        $this->set('reset_resend_seconds', 0);
        Cache::flush();
        $this->set('reset_resend_seconds', 0);
        $this->set('reset_codes_per_hour', 2);
        foreach (range(1, 4) as $i) {
            $this->postJson('/api/forgot', ['email' => 'nia@example.com'])->assertOk();
        }
        Mail::assertSent(PasswordCodeMail::class, 1 + 2);
    }

    public function test_the_ip_is_throttled(): void
    {
        foreach (range(1, 5) as $i) {
            $this->postJson('/api/forgot', ['email' => "x{$i}@example.com"])->assertOk();
        }
        $this->postJson('/api/forgot', ['email' => 'x6@example.com'])->assertStatus(429);
    }

    public function test_an_invited_person_with_no_password_can_set_one_with_a_code_and_the_invite_link_is_cleared(): void
    {
        $u = $this->person();
        DB::table('users')->where('id', $u->id)->update(['password' => null, 'invite_token_hash' => str_repeat('a', 64), 'invite_expires_at' => now()->addDay(), 'invite_requested_at' => now()]);

        $this->reset($this->code())->assertOk();

        $row = DB::table('users')->where('id', $u->id)->first();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $row->password));
        $this->assertNull($row->invite_token_hash);
        $this->assertNull($row->invite_expires_at);
    }

    public function test_a_turned_off_person_cannot_reset(): void
    {
        $u = $this->person();
        $code = $this->code();
        DB::table('users')->where('id', $u->id)->update(['is_active' => false]);

        $this->reset($code)->assertStatus(422);
    }

    public function test_a_failed_send_is_logged_without_the_code(): void
    {
        $this->person();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));

        $this->postJson('/api/forgot', ['email' => 'nia@example.com'])->assertOk();

        $log = ActivityLog::where('action', 'password.code_failed')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('smtp down', json_encode($log->meta));
        $this->assertStringNotContainsString((string) DB::table('users')->value('reset_code_hash'), json_encode($log->meta));
    }

    public function test_the_four_settings_have_defaults_and_ranges(): void
    {
        $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
        Role::cached($admin->role_id);
        app('auth')->forgetGuards();
        $admin = $this->withSession(['login_web_'.sha1(SessionGuard::class) => $admin->id]);

        $s = $admin->getJson('/api/settings')->assertOk()->json('settings');
        $this->assertSame([10, 5, 60, 3], [$s['reset_code_minutes'], $s['reset_code_tries'], $s['reset_resend_seconds'], $s['reset_codes_per_hour']]);

        foreach ([['reset_code_minutes', 0], ['reset_code_minutes', 61], ['reset_code_tries', 0], ['reset_code_tries', 11], ['reset_resend_seconds', 601], ['reset_codes_per_hour', 0], ['reset_codes_per_hour', 21], ['reset_codes_per_hour', 'x']] as [$key, $bad]) {
            $admin->putJson("/api/settings/{$key}", ['value' => $bad])->assertStatus(422);
        }
        $admin->putJson('/api/settings/reset_resend_seconds', ['value' => 0])->assertOk()->assertJsonPath('value', 0);
        $admin->putJson('/api/settings/reset_code_minutes', ['value' => 20])->assertOk()->assertJsonPath('value', 20);
        $this->assertSame(20, Setting::find('reset_code_minutes')->value);

        $this->artisan('vouchify:set-setting', ['key' => 'reset_code_tries', 'value' => '3'])->assertSuccessful();
        $this->artisan('vouchify:set-setting', ['key' => 'reset_code_tries', 'value' => '11'])->assertFailed();
        $this->assertSame(3, Setting::find('reset_code_tries')->value);
    }
}
