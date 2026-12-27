<?php

namespace Tests\Feature;

use App\Mail\PasswordCodeMail;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Mockery;
use Tests\TestCase;

/** "Keep me signed in" (2026-12-27): a 30-day cookie, for password and Google, at no extra query. Socialite is mocked. */
class RememberMeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Cache::flush();
        $this->seed(RoleAndPermissionSeeder::class);
        Mail::fake();
    }

    private function staff(array $attributes = []): User
    {
        return User::factory()->create(['email' => 'as@example.com', 'password' => 'password', 'remember_token' => null, 'is_active' => true,
            'role_id' => Role::where('code', 'admin')->value('id'), ...$attributes]);
    }

    private function customer(): Customer
    {
        $c = new Customer;
        $c->forceFill(['email' => 'maria@example.com', 'name' => 'MARIA SANTOS', 'shopify_customer_id' => '1001', 'is_active' => true, 'password' => 'secret-pass-1'])->save();

        return $c;
    }

    private function google(string $email): void
    {
        $user = (new GoogleUser)->map(['id' => 'g-1', 'name' => 'Someone', 'email' => $email]);
        $user->user = ['email' => $email, 'email_verified' => true];
        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->andReturn($user);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    private function recaller(string $guard = 'web'): string
    {
        return Auth::guard($guard)->getRecallerName();
    }

    public function test_a_ticked_box_keeps_staff_signed_in_for_30_days_in_three_queries(): void
    {
        $user = $this->staff();

        $response = $this->assertMaxQueries(3, fn () => $this->postJson('/login', ['email' => 'as@example.com', 'password' => 'password', 'remember' => true]));

        $response->assertOk();
        $token = $user->fresh()->remember_token;
        $this->assertNotEmpty($token);
        $this->assertNotNull($user->fresh()->last_login_at);
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === $this->recaller());
        $this->assertNotNull($cookie, 'no remember cookie');
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $cookie->getExpiresTime(), 120);
    }

    public function test_an_unticked_box_sets_no_remember_cookie(): void
    {
        $user = $this->staff();

        $response = $this->postJson('/login', ['email' => 'as@example.com', 'password' => 'password'])->assertOk();

        $this->assertNull($user->fresh()->remember_token);
        $this->assertNull(collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === $this->recaller()));
    }

    public function test_the_cookie_signs_staff_back_in_after_the_session_is_gone_but_not_once_turned_off(): void
    {
        $user = $this->staff(['remember_token' => 'tok']);
        $value = $user->id.'|tok|'.$user->getAuthPassword();

        $this->assertMaxQueries(3, fn () => $this->withCookie($this->recaller(), $value)->get('/home'))->assertOk();
        $this->assertAuthenticatedAs($user);

        Auth::forgetGuards();
        $user->forceFill(['is_active' => false])->save();
        $this->withCookie($this->recaller(), $value)->get('/home')->assertRedirect('/login');
    }

    public function test_a_ticked_box_keeps_a_customer_signed_in_in_three_queries(): void
    {
        $c = $this->customer();

        $response = $this->assertMaxQueries(3, fn () => $this->postJson('/login', ['email' => 'maria@example.com', 'password' => 'secret-pass-1', 'remember' => true]));

        $response->assertOk();
        $this->assertNotEmpty($c->fresh()->remember_token);
        $this->assertNotNull($c->fresh()->last_login_at);
        $this->assertNotNull(collect($response->headers->getCookies())->first(fn ($k) => $k->getName() === $this->recaller('customer')));
    }

    public function test_google_carries_the_box_from_the_redirect_to_the_callback(): void
    {
        config(['services.google.client_id' => 'test-id', 'services.google.client_secret' => 'test-secret']);
        $this->get('/auth/google?remember=1')->assertSessionHas('google_remember', true);

        $user = $this->staff();
        $this->google('as@example.com');
        $response = $this->assertMaxQueries(3, fn () => $this->withSession(['google_remember' => true])->get('/auth/google/callback'));

        $response->assertRedirect(url('/home').'#in');
        $this->assertNotEmpty($user->fresh()->remember_token);
        $this->assertNotNull(collect($response->headers->getCookies())->first(fn ($k) => $k->getName() === $this->recaller()));
    }

    public function test_google_without_the_box_sets_no_remember_cookie(): void
    {
        $user = $this->staff();
        $this->google('as@example.com');
        $response = $this->get('/auth/google/callback')->assertRedirect(url('/home').'#in');
        $this->assertNull($user->fresh()->remember_token);
        $this->assertNull(collect($response->headers->getCookies())->first(fn ($k) => $k->getName() === $this->recaller()));
    }

    public function test_google_with_the_box_keeps_a_customer_signed_in_in_three_queries(): void
    {
        $c = $this->customer();
        $this->google('maria@example.com');
        $response = $this->assertMaxQueries(3, fn () => $this->withSession(['google_remember' => true])->get('/auth/google/callback'));
        $this->assertNotEmpty($c->fresh()->remember_token);
        $this->assertNotNull(collect($response->headers->getCookies())->first(fn ($k) => $k->getName() === $this->recaller('customer')));
    }

    public function test_a_new_password_ends_keep_me_signed_in_everywhere(): void
    {
        $user = $this->staff(['remember_token' => 'tok']);
        $this->postJson('/api/forgot', ['email' => 'as@example.com'])->assertOk();
        $code = Mail::sent(PasswordCodeMail::class)->last()->code;

        $this->postJson('/api/forgot/reset', ['email' => 'as@example.com', 'code' => $code, 'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'])->assertOk();

        $this->assertNull($user->fresh()->remember_token);
    }
}
