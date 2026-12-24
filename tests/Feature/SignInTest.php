<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use LogicException;
use Tests\TestCase;

class SignInTest extends TestCase
{
    use RefreshDatabase;

    private function staff(array $attributes = []): User
    {
        return User::factory()->create(['email' => 'as@example.com', 'remember_token' => null, ...$attributes]);
    }

    /** Signed in the way a real browser is: a user id in the session, so auth costs its real query. */
    private function signedIn(User $user): static
    {
        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function signIn(string $email = 'as@example.com', string $password = 'password')
    {
        return $this->postJson('/login', ['email' => $email, 'password' => $password]);
    }

    public function test_sign_in_works_in_three_queries_and_is_logged(): void
    {
        $user = $this->staff();

        $response = $this->assertMaxQueries(3, fn () => $this->signIn());

        $response->assertOk()->assertJson(['redirect' => url('/home')]);
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);
        $log = ActivityLog::sole();
        $this->assertSame(['login', 'user', $user->id, 'user', $user->id, '127.0.0.1'],
            [$log->action, $log->actor_type, $log->actor_id, $log->subject_type, $log->subject_id, $log->ip]);
    }

    public function test_a_wrong_password_fails_in_two_queries_with_the_generic_message_and_is_logged(): void
    {
        $this->staff();

        $response = $this->assertMaxQueries(3, fn () => $this->signIn(password: 'nope'));

        $response->assertStatus(422)->assertExactJson(['message' => 'Email or password is wrong.']);
        $this->assertGuest();
        $log = ActivityLog::sole();
        $this->assertSame(['login.failed', 'guest', null], [$log->action, $log->actor_type, $log->actor_id]);
        $this->assertSame(['email' => 'as@example.com'], $log->meta);
    }

    public function test_an_unknown_email_and_an_inactive_user_get_the_same_message(): void
    {
        $this->staff(['is_active' => false]);

        $this->signIn()->assertStatus(422)->assertExactJson(['message' => 'Email or password is wrong.']);
        $this->signIn('nobody@example.com')->assertStatus(422)->assertExactJson(['message' => 'Email or password is wrong.']);
        $this->assertGuest();
    }

    public function test_the_sixth_try_in_a_minute_is_refused_without_a_query(): void
    {
        $this->staff();
        for ($i = 0; $i < 5; $i++) {
            $this->signIn(password: 'nope')->assertStatus(422);
        }

        $response = $this->assertMaxQueries(0, fn () => $this->signIn());

        $response->assertStatus(429)->assertJsonPath('message', fn ($m) => str_starts_with($m, 'Too many tries. Wait '));
        $this->assertGuest();
    }

    /** QA-08: one IP trying a password on many accounts. */
    public function test_twenty_failed_tries_from_one_ip_block_it_whatever_the_emails(): void
    {
        $this->staff();
        for ($i = 0; $i < 20; $i++) {
            $this->signIn("spray{$i}@example.com")->assertStatus(422);
        }

        $this->assertMaxQueries(0, fn () => $this->signIn())->assertStatus(429)->assertJsonPath('message', 'Too many tries. Wait 10 minutes.');
        $this->assertGuest();

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])->signIn('spray0@example.com')->assertStatus(422); // another IP is not blocked
        $this->travel(601)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->signIn()->assertOk();
    }

    public function test_a_sign_in_neither_counts_against_the_ip_nor_clears_its_count(): void
    {
        $this->staff();
        for ($i = 0; $i < 19; $i++) {
            $this->signIn("spray{$i}@example.com")->assertStatus(422);
        }

        $this->signIn()->assertOk();
        $this->flushSession();
        app('auth')->forgetGuards();

        $this->signIn('spray19@example.com')->assertStatus(422); // the 20th failed try
        $this->signIn('spray20@example.com')->assertStatus(429);
    }

    public function test_missing_fields_are_rejected_before_any_query(): void
    {
        $response = $this->assertMaxQueries(0, fn () => $this->postJson('/login', ['email' => 'not-an-email']));

        $response->assertStatus(422)->assertJsonValidationErrors(['email', 'password']);
    }

    /** QA-29: MySQL finds as@example.com by an accented spelling (SQLite does not), so it must never reach a query. */
    public function test_an_accented_email_is_refused_before_any_query_on_every_form(): void
    {
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class); // 12 asks in a row, all from one IP
        $new = ['code' => '123456', 'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'];

        foreach (['as@exâmple.com', 'ás@example.com', 'AS@EXÂMPLE.COM'] as $email) {
            foreach (['/login' => ['password' => 'password'], '/api/forgot' => [], '/api/forgot/reset' => $new, '/api/welcome' => [], '/api/welcome/reset' => $new] as $url => $body) {
                $this->assertMaxQueries(0, fn () => $this->postJson($url, ['email' => $email, ...$body]))
                    ->assertStatus(422)->assertJsonPath('errors.email', ['Enter a valid email.']);
            }
        }
        Mail::assertNothingSent();
    }

    public function test_sign_out_costs_two_queries_ends_the_session_and_is_logged(): void
    {
        $user = $this->staff();

        $response = $this->assertMaxQueries(2, fn () => $this->signedIn($user)->post('/logout'));

        $response->assertRedirect('/login');
        $this->assertGuest();
        $this->assertSame('logout', ActivityLog::sole()->action);
    }

    public function test_home_costs_one_query_when_signed_in_and_sends_guests_to_login_for_free(): void
    {
        $user = $this->staff();

        $this->assertMaxQueries(1, fn () => $this->signedIn($user)->get('/home'))
            ->assertOk()->assertSee('Log out');

        $this->flushSession();
        app('auth')->forgetGuards();
        $this->assertMaxQueries(0, fn () => $this->get('/home'))->assertRedirect('/login');
    }

    public function test_a_signed_in_user_is_sent_from_login_to_home_in_one_query(): void
    {
        $user = $this->staff();

        $this->assertMaxQueries(1, fn () => $this->signedIn($user)->get('/login'))->assertRedirect('/home');
    }

    public function test_staff_switched_off_mid_session_are_signed_out(): void
    {
        $user = $this->staff(['is_active' => false]);

        $this->signedIn($user)->get('/home')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_log_rows_can_never_be_changed_or_deleted(): void
    {
        $log = ActivityLog::record('login', 'system');

        try {
            $log->update(['action' => 'edited']);
            $this->fail('An update went through.');
        } catch (LogicException) {
        }
        try {
            $log->delete();
            $this->fail('A delete went through.');
        } catch (LogicException) {
        }

        $this->assertSame('login', ActivityLog::sole()->action);
    }
}
