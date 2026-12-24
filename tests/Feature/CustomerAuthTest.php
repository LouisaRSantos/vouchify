<?php

namespace Tests\Feature;

use App\Mail\CustomerCodeMail;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Support\CacheWarmer;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Mockery;
use Tests\TestCase;

/** Customer sign-in (slice 30a): password, Google, the "Set up your account" code, and the wall between staff and customers. */
class CustomerAuthTest extends TestCase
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

    private function customer(array $attributes = []): Customer
    {
        $c = new Customer;
        $c->forceFill(['email' => 'maria@example.com', 'name' => 'MARIA SANTOS', 'shopify_customer_id' => '1001', 'is_active' => true, 'password' => 'secret-pass-1', ...$attributes])->save();

        return $c;
    }

    private function staff(array $attributes = []): User
    {
        return User::factory()->create(['email' => 'as@example.com', 'remember_token' => null, 'is_active' => true, 'role_id' => Role::where('code', 'admin')->value('id'), ...$attributes]);
    }

    /** Signed in the way a real browser is: an id in the session, so auth costs its real query. */
    private function signedIn(Customer $c): static
    {
        return $this->withSession(['login_customer_'.sha1(SessionGuard::class) => $c->id]);
    }

    private function signIn(string $email = 'maria@example.com', string $password = 'secret-pass-1')
    {
        return $this->postJson('/login', ['email' => $email, 'password' => $password]);
    }

    private function google(string $email, bool $verified = true): void
    {
        $user = (new GoogleUser)->map(['id' => 'g-1', 'name' => 'Someone', 'email' => $email]);
        $user->user = ['email' => $email, 'email_verified' => $verified];
        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->andReturn($user);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    private function code(string $email = 'maria@example.com'): string
    {
        $this->postJson('/api/welcome', ['email' => $email])->assertOk();
        $sent = Mail::sent(CustomerCodeMail::class);
        $this->assertNotEmpty($sent, 'no mail was sent');

        return $sent->last()->code;
    }

    private function reset(string $code, string $password = 'brand-new-pass')
    {
        return $this->postJson('/api/welcome/reset', ['email' => 'maria@example.com', 'code' => $code, 'password' => $password, 'password_confirmation' => $password]);
    }

    // sign-in with a password

    public function test_a_customer_signs_in_in_three_queries_and_it_is_logged(): void
    {
        $c = $this->customer();

        $this->assertMaxQueries(3, fn () => $this->signIn())->assertOk()->assertJson(['redirect' => url('/home')]);

        $this->assertTrue(auth('customer')->check());
        $this->assertFalse(auth('web')->check());
        $this->assertNotNull($c->fresh()->last_login_at);
        $log = ActivityLog::sole();
        $this->assertSame(['login', 'customer', $c->id, 'customer', $c->id], [$log->action, $log->actor_type, $log->actor_id, $log->subject_type, $log->subject_id]);
    }

    public function test_every_way_of_not_being_allowed_gets_the_same_answer(): void
    {
        $this->customer(['email' => 'wrong@example.com']);
        $this->customer(['email' => 'noshopify@example.com', 'shopify_customer_id' => null]);
        $this->customer(['email' => 'off@example.com', 'is_active' => false, 'shopify_customer_id' => '1002']);
        $this->customer(['email' => 'nopass@example.com', 'password' => null, 'shopify_customer_id' => '1003']);

        $this->assertMaxQueries(3, fn () => $this->signIn('wrong@example.com', 'nope'))->assertStatus(422)->assertExactJson(['message' => 'Email or password is wrong.']);
        foreach (['noshopify@example.com', 'off@example.com', 'nopass@example.com', 'nobody@example.com'] as $email) {
            $this->signIn($email)->assertStatus(422)->assertExactJson(['message' => 'Email or password is wrong.']);
        }
        $this->assertGuest('customer');
        $this->assertSame(5, ActivityLog::where('action', 'login.failed')->count());
    }

    /** QA-08: the time of an answer must not show who has an account, so every wrong try does one password check and never sleeps. */
    public function test_every_wrong_try_costs_one_password_check(): void
    {
        $this->staff();
        $this->staff(['email' => 'staffoff@example.com', 'is_active' => false]);
        $this->customer();
        $this->customer(['email' => 'nopass@example.com', 'password' => null, 'shopify_customer_id' => '1002']);
        $this->customer(['email' => 'noshopify@example.com', 'shopify_customer_id' => null]);
        Sleep::fake();
        Hash::swap($hasher = new class(['rounds' => 4]) extends BcryptHasher
        {
            public int $runs = 0;

            public function make(#[\SensitiveParameter] $value, array $options = [])
            {
                $this->runs++;

                return parent::make($value, $options);
            }

            public function check(#[\SensitiveParameter] $value, $hashedValue, array $options = [])
            {
                $this->runs++;

                return parent::check($value, $hashedValue, $options);
            }
        });

        foreach (['as', 'staffoff', 'maria', 'nopass', 'noshopify', 'nobody'] as $name) {
            $hasher->runs = 0;
            $this->signIn("{$name}@example.com", 'nope')->assertStatus(422);
            $this->assertSame(1, $hasher->runs, $name);
        }
        Sleep::assertNeverSlept();
    }

    public function test_the_sixth_try_is_throttled(): void
    {
        $this->customer();
        foreach (range(1, 5) as $i) {
            $this->signIn(password: 'nope')->assertStatus(422);
        }
        $this->signIn()->assertStatus(429);
    }

    public function test_staff_come_first_when_an_email_is_both(): void
    {
        $this->customer(['email' => 'as@example.com']);
        $this->staff(['password' => 'secret-pass-1']);

        $this->signIn('as@example.com')->assertOk();

        $this->assertTrue(auth('web')->check());
        $this->assertFalse(auth('customer')->check());
    }

    // Google

    public function test_google_signs_in_a_customer_with_a_shopify_id_in_three_queries(): void
    {
        config(['services.google.client_id' => 'test-id', 'services.google.client_secret' => 'test-secret']);
        $c = $this->customer(['password' => null]);
        $this->google('Maria@Example.com');

        $this->assertMaxQueries(3, fn () => $this->get('/auth/google/callback'))->assertRedirect(url('/home').'#in');

        $this->assertTrue(auth('customer')->check());
        $this->assertNotNull($c->fresh()->last_login_at);
        $log = ActivityLog::sole();
        $this->assertSame(['login', 'customer', ['provider' => 'google']], [$log->action, $log->actor_type, $log->meta]);
    }

    public function test_google_refuses_the_rest_and_creates_nobody(): void
    {
        config(['services.google.client_id' => 'test-id', 'services.google.client_secret' => 'test-secret']);
        $this->customer(['email' => 'noshopify@example.com', 'shopify_customer_id' => null]);
        $this->customer(['email' => 'off@example.com', 'is_active' => false, 'shopify_customer_id' => '1002']);
        $this->customer();

        foreach ([['noshopify@example.com', true], ['off@example.com', true], ['stranger@example.com', true], ['maria@example.com', false]] as [$email, $verified]) {
            $this->google($email, $verified);
            $this->assertMaxQueries(3, fn () => $this->get('/auth/google/callback'))->assertRedirect('/login?e=google_denied');
        }
        $this->assertGuest('customer');
        $this->assertSame(3, Customer::count());
    }

    // Set up your account

    public function test_the_page_is_a_shell_and_the_sign_in_card_links_to_it(): void
    {
        $this->assertMaxQueries(0, fn () => $this->get('/welcome')->assertOk()->assertSee('<title>Set up your account · Vouchify</title>', false)->assertSee("card('welcome')", false)->assertSee("forgot('/api/welcome')"));
        $this->get('/forgot')->assertOk()->assertSee("card('forgot')", false)->assertDontSee("card('welcome')", false);
        $this->get('/login')->assertOk()->assertSee(url('/welcome'), false)->assertSee('New here? Set up your account');
    }

    public function test_a_code_goes_to_a_customer_with_a_shopify_id_and_is_stored_only_as_a_hash(): void
    {
        $this->customer(['password' => null]);

        $this->assertMaxQueries(3, fn () => $this->postJson('/api/welcome', ['email' => 'Maria@Example.com ']))->assertOk()->assertJson(['ok' => true, 'wait' => 60, 'minutes' => 10]);

        Mail::assertSent(CustomerCodeMail::class, 1);
        $mail = Mail::sent(CustomerCodeMail::class)->first();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $mail->code);
        $this->assertTrue($mail->hasTo('maria@example.com'));
        $row = DB::table('customers')->where('email', 'maria@example.com')->first();
        $this->assertSame(hash_hmac('sha256', 'maria@example.com|'.$mail->code, config('app.key')), $row->reset_code_hash);
        $this->assertStringNotContainsString($mail->code, json_encode(ActivityLog::all()->toArray()));
    }

    public function test_unknown_staff_inactive_and_no_shopify_id_get_the_same_answer_and_no_mail(): void
    {
        $this->customer(['email' => 'noshopify@example.com', 'shopify_customer_id' => null]);
        $this->customer(['email' => 'off@example.com', 'is_active' => false, 'shopify_customer_id' => '1002']);
        $this->staff();

        foreach (['noshopify@example.com', 'off@example.com', 'as@example.com', 'nobody@example.com'] as $email) {
            $this->postJson('/api/welcome', ['email' => $email])->assertOk()->assertExactJson(['ok' => true, 'wait' => 60, 'minutes' => 10]);
        }
        Mail::assertNothingSent();
        $this->assertSame(0, ActivityLog::where('action', 'like', 'password.%')->count());
    }

    public function test_a_second_code_inside_the_wait_is_not_sent(): void
    {
        $this->customer();

        $this->postJson('/api/welcome', ['email' => 'maria@example.com'])->assertOk();
        $this->postJson('/api/welcome', ['email' => 'maria@example.com'])->assertOk();

        Mail::assertSent(CustomerCodeMail::class, 1);
    }

    public function test_the_right_code_sets_the_password_once_and_nobody_is_signed_in(): void
    {
        $c = $this->customer(['password' => null]);
        $code = $this->code();

        $this->assertMaxQueries(3, fn () => $this->reset($code))->assertOk()->assertJson(['redirect' => url('/login?e=password_changed')]);

        $this->assertGuest('customer');
        $this->assertTrue(Hash::check('brand-new-pass', $c->fresh()->password));
        $this->assertNull(DB::table('customers')->where('id', $c->id)->value('reset_code_hash'));
        $this->assertSame('password.reset', ActivityLog::latest('id')->value('action'));
        $this->reset($code, 'another-pass-1')->assertStatus(422); // a code works once
        $this->signIn(password: 'brand-new-pass')->assertOk();
    }

    public function test_a_wrong_code_is_refused_and_too_many_lock_the_real_one(): void
    {
        $c = $this->customer();
        $code = $this->code();
        $wrong = $code === '000000' ? '111111' : '000000';

        foreach (range(1, 5) as $i) {
            $this->assertMaxQueries(3, fn () => $this->reset($wrong))->assertStatus(422);
        }
        $this->reset($code)->assertStatus(422);
        $this->assertFalse(Hash::check('brand-new-pass', $c->fresh()->password));
    }

    // the wall between staff and customers

    public function test_a_signed_in_customer_gets_the_customer_home_and_me(): void
    {
        $c = $this->customer();
        CacheWarmer::run(); // the Customer role's pages come from the cache, which a page never fills

        $this->assertMaxQueries(1, fn () => $this->signedIn($c)->get('/home'))->assertOk()->assertSee('customerHome', false);
        $this->assertMaxQueries(1, fn () => $this->signedIn($c)->getJson('/api/me'))->assertOk()
            ->assertJson(['name' => 'MARIA SANTOS', 'role' => 'Customer', 'find' => false, 'bell' => true])
            ->assertJsonPath('pages.0.key', 'home')->assertJsonPath('pages.1.key', 'orders')->assertJsonPath('pages.2.key', 'requests')
            ->assertJsonMissingPath('password');
    }

    public function test_a_customer_cannot_reach_a_staff_route(): void
    {
        $c = $this->customer();

        // not /api/notifications: the bell is shared since slice 35 (NotificationTest checks a customer hears only their own)
        foreach (['/api/requests', '/api/vouchers', '/api/customers', '/api/pulse', '/api/users', '/api/settings', '/api/dashboard'] as $url) {
            $this->signedIn($c)->getJson($url)->assertUnauthorized();
        }
        foreach (['/requests', '/vouchers', '/users', '/settings'] as $url) {
            $this->signedIn($c)->get($url)->assertRedirect('/login');
        }
    }

    public function test_staff_are_signed_in_as_staff_only_and_see_the_staff_home(): void
    {
        $u = $this->staff();

        $this->actingAs($u)->get('/home')->assertOk()->assertDontSee('Hi,', false);
        $this->actingAs($u)->getJson('/api/me')->assertOk()->assertJsonPath('email', 'as@example.com');
        $this->assertFalse(auth('customer')->check());
    }

    public function test_someone_signed_in_is_sent_home_from_the_login_and_welcome_pages(): void
    {
        $c = $this->customer();

        $this->signedIn($c)->get('/login')->assertRedirect('/home');
        $this->signedIn($c)->get('/welcome')->assertRedirect('/home');
        $this->actingAs($this->staff())->get('/welcome')->assertRedirect('/home');
    }

    public function test_a_customer_signs_out_in_two_queries_and_it_is_logged(): void
    {
        $c = $this->customer();

        $this->assertMaxQueries(2, fn () => $this->signedIn($c)->post('/logout'))->assertRedirect('/login');

        $log = ActivityLog::sole();
        $this->assertSame(['logout', 'customer', $c->id], [$log->action, $log->actor_type, $log->actor_id]);
    }

    public function test_a_customer_turned_off_mid_session_is_signed_out(): void
    {
        $c = $this->customer(['is_active' => false]);

        $this->signedIn($c)->getJson('/api/me')->assertUnauthorized();
    }
}
