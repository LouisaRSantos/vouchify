<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The privacy policy: one public page for everyone, reached from the sign-in card and the account menu. */
class PrivacyPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_anyone_can_open_it_in_no_queries(): void
    {
        $customer = new Customer;
        $customer->forceFill(['email' => 'maria@example.com', 'name' => 'MARIA SANTOS', 'shopify_customer_id' => '1001', 'is_active' => true])->save();
        $staff = User::factory()->create(['is_active' => true, 'role_id' => Role::where('code', 'admin')->value('id')]);

        // an id in the session, as a real browser has, so a page that did ask who it is would cost a query
        $guard = sha1(SessionGuard::class);
        foreach ([[], ["login_customer_{$guard}" => $customer->id], ["login_web_{$guard}" => $staff->id]] as $session) {
            $this->flushSession();
            $this->assertMaxQueries(0, fn () => $this->withSession($session)->get('/privacy')->assertOk()
                ->assertSee('<title>Privacy policy · Vouchify</title>', false)->assertSee('Bounty Plus, Inc.')->assertSee('mailto:biu@bounty.com.ph', false));
        }
    }

    public function test_it_never_names_the_internal_systems(): void
    {
        // customers never see these words (docs/rules.md, Roles)
        $this->assertDoesNotMatchRegularExpression('/\b(BOS|ERP)\b/', $this->get('/privacy')->getContent());
    }

    public function test_the_sign_in_card_and_the_account_menu_link_to_it(): void
    {
        $link = 'href="'.route('privacy').'"';
        $this->get('/login')->assertOk()->assertSee($link, false);

        $staff = User::factory()->create(['is_active' => true, 'role_id' => Role::where('code', 'admin')->value('id')]);
        $this->actingAs($staff)->get('/home')->assertOk()->assertSee($link, false);
    }
}
