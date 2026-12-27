<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Support\CacheWarmer;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** The Guide (docs/design.md, Guide): the steps each person gets, and saving that they saw it. */
class WalkthroughTest extends TestCase
{
    use RefreshDatabase;

    private const CHECK = ['needs', 'dr', 'amount', 'approve', 'sendback', 'guide'];

    private const VERIFY = ['needs', 'verify', 'endorse', 'return', 'ra', 'guide'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RoleAndPermissionSeeder::class);
        Cache::flush();
        CacheWarmer::run();
    }

    private function staff(string $role): User
    {
        return User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
    }

    private function customer(): Customer
    {
        $c = new Customer;
        $c->forceFill(['email' => 'maria@example.com', 'name' => 'MARIA SANTOS', 'shopify_customer_id' => '1001', 'is_active' => true, 'password' => 'secret-pass-1'])->save();

        return $c;
    }

    /** Signed in the way a real browser is: an id in the session, so auth costs its real query. */
    private function acting(User|Customer $who): static
    {
        app('auth')->forgetGuards();
        $this->flushSession(); // a test that switches person must not stay signed in as the one before
        $guard = $who instanceof Customer ? 'customer' : 'web';

        return $this->withSession(["login_{$guard}_".sha1(SessionGuard::class) => $who->id]);
    }

    private function tour(User|Customer $who): array
    {
        return $this->acting($who)->getJson('/api/me')->assertOk()->json('tour');
    }

    public function test_each_person_gets_only_the_steps_their_permissions_allow(): void
    {
        $this->assertSame(self::VERIFY, $this->tour($this->staff('account_specialist'))['steps']);
        $this->assertSame(self::VERIFY, $this->tour($this->staff('admin'))['steps']);
        $this->assertSame(self::CHECK, $this->tour($this->staff('logistics'))['steps']);
        $this->assertSame(['file', 'proof', 'track', 'egg', 'code', 'guide'], $this->tour($this->customer())['steps']);

        $none = Role::forceCreate(['code' => 'clerk', 'name' => 'Clerk', 'is_system' => false, 'is_staff' => true]);
        $this->assertSame([], $this->tour(User::factory()->create(['role_id' => $none->id]))['steps']);
    }

    public function test_every_step_has_its_words_in_the_front_end(): void
    {
        $js = file_get_contents(resource_path('js/guide-steps.js'));

        foreach (array_unique([...self::VERIFY, ...self::CHECK, 'file', 'proof', 'track', 'egg', 'code']) as $id) {
            $this->assertStringContainsString("\n    {$id}: {\n        en:", $js);
        }
    }

    public function test_seen_and_language_are_saved_on_the_account_in_two_queries(): void
    {
        foreach ([$this->staff('logistics'), $this->customer()] as $who) {
            $this->assertSame(['seen' => false, 'lang' => 'en'], array_diff_key($this->tour($who), ['steps' => 0]));

            $this->assertMaxQueries(2, fn () => $this->acting($who)->postJson('/api/walkthrough', ['lang' => 'tl'])->assertOk());
            $this->assertSame(['seen' => false, 'lang' => 'tl'], array_diff_key($this->tour($who), ['steps' => 0]));

            $this->assertMaxQueries(2, fn () => $this->acting($who)->postJson('/api/walkthrough', ['seen' => true])->assertOk());
            $this->assertSame(['seen' => true, 'lang' => 'tl'], array_diff_key($this->tour($who->fresh()), ['steps' => 0]));
        }
    }

    public function test_one_account_saves_only_its_own_row(): void
    {
        [$one, $other] = [$this->staff('logistics'), $this->staff('logistics')];
        $this->acting($one)->postJson('/api/walkthrough', ['seen' => true, 'id' => $other->id])->assertOk();

        $this->assertNotNull($one->fresh()->walkthrough_seen_at);
        $this->assertNull($other->fresh()->walkthrough_seen_at);
    }

    public function test_a_visitor_and_a_bad_value_are_refused(): void
    {
        $this->postJson('/api/walkthrough', ['seen' => true])->assertUnauthorized();

        $who = $this->staff('admin');
        $this->assertMaxQueries(1, fn () => $this->acting($who)->postJson('/api/walkthrough', ['lang' => 'fr'])->assertUnprocessable());
        $this->acting($who)->postJson('/api/walkthrough', ['seen' => false])->assertUnprocessable();
    }
}
