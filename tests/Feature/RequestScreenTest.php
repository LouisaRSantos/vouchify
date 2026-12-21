<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** The page shell at /requests/{id}. It holds no data: the JSON endpoints are in RequestDetailTest. */
class RequestScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function as(string $role): static
    {
        $user = User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
        Role::cached($user->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    public function test_the_shell_is_one_query_and_holds_no_request_data(): void
    {
        $admin = $this->as('admin');
        $res = $this->assertMaxQueries(2, fn () => $admin->get('/requests/123')); // session user + role

        $res->assertOk()->assertSee('x-data="request"', false)->assertDontSee('RTV-');
    }

    public function test_staff_with_either_view_permission_can_open_it(): void
    {
        $this->as('account_specialist')->get('/requests/1')->assertOk();
        $this->as('logistics')->get('/requests/1')->assertOk();
    }

    public function test_guests_go_to_login_and_a_role_without_the_permission_gets_403(): void
    {
        $this->get('/requests/1')->assertRedirect('/login');

        Role::create(['code' => 'viewer', 'name' => 'Viewer', 'is_system' => false]);
        $this->as('viewer')->get('/requests/1')->assertForbidden();
    }

    public function test_the_id_must_be_a_number_and_new_still_works(): void
    {
        $this->as('admin')->get('/requests/abc')->assertNotFound();
        $this->as('admin')->get('/requests/new')->assertOk()->assertDontSee('x-data="request"', false);
    }

    public function test_the_list_page_carries_the_popup_and_the_full_page_does_not_double_it(): void
    {
        $admin = $this->as('admin');

        // the popup is part of the list shell (one query, no request data), the page has the body but no dialog
        $this->assertMaxQueries(2, fn () => $admin->get('/requests')->assertOk()->assertSee('class="rqm"', false)->assertSee('request({ pop: true })', false)->assertDontSee('RTV-'));
        $this->as('admin')->get('/requests/1')->assertOk()->assertSee('x-data="request"', false)->assertSee('Back to Requests')->assertDontSee('class="rqm"', false);
    }
}
