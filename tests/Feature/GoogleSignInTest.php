<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/** Socialite is always mocked: these tests never reach Google. */
class GoogleSignInTest extends TestCase
{
    use RefreshDatabase;

    private function withGoogleKeys(): void
    {
        config(['services.google.client_id' => 'test-id', 'services.google.client_secret' => 'test-secret']);
    }

    /** Make Socialite hand back this Google account (or throw, if $account is a Throwable). */
    private function google(GoogleUser|RuntimeException $account): void
    {
        $provider = Mockery::mock(Provider::class);
        $expect = $provider->shouldReceive('user');
        $account instanceof RuntimeException ? $expect->andThrow($account) : $expect->andReturn($account);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    private function account(string $email, bool $verified = true): GoogleUser
    {
        $user = (new GoogleUser)->map(['id' => 'g-1', 'name' => 'Someone', 'email' => $email]);
        $user->user = ['email' => $email, 'email_verified' => $verified];

        return $user;
    }

    private function staff(array $attributes = []): User
    {
        return User::factory()->create(['email' => 'as@example.com', 'remember_token' => null, ...$attributes]);
    }

    public function test_the_button_shows_only_when_google_is_set_up(): void
    {
        $this->withoutVite();

        $this->get('/login')->assertOk()->assertDontSee('Continue with Google');

        $this->withGoogleKeys();
        $html = $this->get('/login')->assertOk()->assertSee('Continue with Google')->getContent();
        $this->assertStringContainsString('href="'.url('/auth/google').'"', $html);
        // the logo is inline, so the page still loads nothing from Google
        $this->assertStringNotContainsString('gstatic', $html);
        $this->assertStringNotContainsString('googleusercontent', $html);
    }

    public function test_the_redirect_goes_to_google_in_no_queries(): void
    {
        $this->withGoogleKeys();

        $response = $this->assertMaxQueries(0, fn () => $this->get('/auth/google'));

        $response->assertRedirectContains('https://accounts.google.com/o/oauth2/auth');
        $this->assertStringContainsString('client_id=test-id', $response->headers->get('Location'));
    }

    public function test_the_redirect_without_keys_goes_back_to_login_with_a_code(): void
    {
        $this->get('/auth/google')->assertRedirect('/login?e=google_off');
    }

    public function test_an_active_staff_member_signs_in_in_three_queries_and_it_is_logged(): void
    {
        $user = $this->staff();
        $this->google($this->account('As@Example.com'));

        $response = $this->assertMaxQueries(3, fn () => $this->get('/auth/google/callback'));

        $response->assertRedirect(url('/home').'#in');
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);
        $log = ActivityLog::sole();
        $this->assertSame(['login', 'user', $user->id, ['provider' => 'google']], [$log->action, $log->actor_type, $log->actor_id, $log->meta]);
    }

    public function test_an_unknown_email_is_refused_and_no_account_is_created(): void
    {
        $this->staff();
        $this->google($this->account('stranger@example.com'));

        $response = $this->assertMaxQueries(3, fn () => $this->get('/auth/google/callback'));

        $response->assertRedirect('/login?e=google_denied');
        $this->assertGuest();
        $this->assertSame(1, User::count());
        $log = ActivityLog::sole();
        $this->assertSame(['login.failed', 'guest', ['provider' => 'google', 'email' => 'stranger@example.com']], [$log->action, $log->actor_type, $log->meta]);
    }

    public function test_an_inactive_staff_member_is_refused(): void
    {
        $this->staff(['is_active' => false]);
        $this->google($this->account('as@example.com'));

        $this->get('/auth/google/callback')->assertRedirect('/login?e=google_denied');
        $this->assertGuest();
    }

    public function test_an_email_google_has_not_verified_is_refused(): void
    {
        $this->staff();
        $this->google($this->account('as@example.com', verified: false));

        $this->get('/auth/google/callback')->assertRedirect('/login?e=google_denied');
        $this->assertGuest();
    }

    /** QA-29: MySQL would match this to as@example.com, so only the log row is written: no account is looked up. */
    public function test_an_accented_email_from_google_is_refused_without_looking_for_an_account(): void
    {
        $this->staff();
        $this->google($this->account('as@exâmple.com'));

        $this->assertMaxQueries(1, fn () => $this->get('/auth/google/callback'))->assertRedirect('/login?e=google_denied');
        $this->assertGuest();
        $this->assertSame('login.failed', ActivityLog::sole()->action);
    }

    public function test_a_cancel_at_google_costs_no_queries(): void
    {
        $response = $this->assertMaxQueries(0, fn () => $this->get('/auth/google/callback?error=access_denied'));

        $response->assertRedirect('/login?e=google_cancelled');
        $this->assertGuest();
        $this->assertSame(0, ActivityLog::count());
    }

    public function test_a_failed_exchange_with_google_goes_back_to_login(): void
    {
        $this->google(new RuntimeException('state mismatch'));

        $this->assertMaxQueries(0, fn () => $this->get('/auth/google/callback'))->assertRedirect('/login?e=google_failed');
        $this->assertGuest();
    }

    public function test_a_signed_in_user_is_sent_home_instead_of_to_google(): void
    {
        $user = $this->staff();
        $this->withGoogleKeys();

        $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id])
            ->get('/auth/google')->assertRedirect('/home');
    }
}
