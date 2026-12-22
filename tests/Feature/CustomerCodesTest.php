<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\CustomerBosCode;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** The BOS codes under a customer: list, add, confirm and remove (slice 15c), and their counts on the Customers list. */
class CustomerCodesTest extends TestCase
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

    private function customer(string $name = 'Ana Reyes'): Customer
    {
        return Customer::forceCreate(['name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@example.com']);
    }

    private function code(Customer $c, string $code, bool $confirmed = false): CustomerBosCode
    {
        return CustomerBosCode::create(['customer_id' => $c->id, 'bos_cust_no' => $code, 'source' => 'history', 'confirmed_at' => $confirmed ? now() : null]);
    }

    public function test_lists_a_customers_codes_in_two_queries(): void
    {
        $ana = $this->customer();
        $this->code($ana, 'B2', true);
        $this->code($ana, 'A1');
        $this->code($this->customer('Zed Cruz'), 'Z9');
        $admin = $this->as('admin');

        $r = $this->assertMaxQueries(2, fn () => $admin->getJson("/api/customers/{$ana->id}/codes")->assertOk());

        $this->assertSame(['A1', 'B2'], array_column($r->json('items'), 'code'));
        $this->assertSame([null, true], [$r->json('items.0.confirmed_at'), $r->json('items.1.confirmed_at') !== null]);
        $this->assertSame('history', $r->json('items.0.source'));
    }

    public function test_adds_a_code_by_hand_and_logs_it(): void
    {
        $ana = $this->customer();
        $admin = $this->as('admin');

        $r = $this->assertMaxQueries(3, fn () => $admin->postJson("/api/customers/{$ana->id}/codes", ['bos_cust_no' => ' 40005497 ', 'branch_name' => 'Main branch'])->assertCreated());

        $r->assertJsonPath('item.code', '40005497')->assertJsonPath('item.source', 'manual')->assertJsonPath('item.confirmed_at', null);
        $row = CustomerBosCode::sole();
        $this->assertSame([$ana->id, '40005497', 'Main branch', 'manual', null], [$row->customer_id, $row->bos_cust_no, $row->branch_name, $row->source, $row->confirmed_at]);
        $log = ActivityLog::where('action', 'customer.code_added')->sole();
        $this->assertSame([$ana->id, '40005497'], [$log->subject_id, $log->meta['code']]);
    }

    public function test_a_code_that_belongs_to_someone_else_is_refused_by_name(): void
    {
        $ana = $this->customer();
        $zed = $this->customer('Zed Cruz');
        $this->code($zed, 'Z9');
        $admin = $this->as('admin');

        $other = $this->assertMaxQueries(3, fn () => $admin->postJson("/api/customers/{$ana->id}/codes", ['bos_cust_no' => 'Z9'])->assertStatus(409));
        $this->assertStringContainsString('Zed Cruz', $other->json('message'));
        $same = $admin->postJson("/api/customers/{$zed->id}/codes", ['bos_cust_no' => 'Z9'])->assertStatus(409);
        $this->assertStringContainsString('already on this customer', $same->json('message'));
        $admin->postJson("/api/customers/{$ana->id}/codes", ['bos_cust_no' => '  '])->assertStatus(422);
        $admin->postJson('/api/customers/99999/codes', ['bos_cust_no' => 'NEW'])->assertNotFound();

        $this->assertSame(1, CustomerBosCode::count());
        $this->assertSame(0, ActivityLog::count());
    }

    public function test_confirm_and_unconfirm_log_before_and_after(): void
    {
        $ana = $this->customer();
        $code = $this->code($ana, 'A1');
        $admin = $this->as('admin');

        $this->assertMaxQueries(3, fn () => $admin->patchJson("/api/customers/{$ana->id}/codes/{$code->id}", ['confirmed' => true])->assertOk());

        $this->assertNotNull($code->refresh()->confirmed_at);
        $log = ActivityLog::where('action', 'customer.code_confirmed')->sole();
        $this->assertEquals([$ana->id, 'A1', false, true], [$log->subject_id, $log->meta['code'], $log->meta['before']['confirmed'], $log->meta['after']['confirmed']]);

        $admin->patchJson("/api/customers/{$ana->id}/codes/{$code->id}", ['confirmed' => false])->assertOk();
        $this->assertNull($code->refresh()->confirmed_at);
        $this->assertSame(1, ActivityLog::where('action', 'customer.code_unconfirmed')->count());
    }

    public function test_branch_and_mother_flag_change_without_touching_confirmation(): void
    {
        $ana = $this->customer();
        $code = $this->code($ana, 'A1', true);
        $admin = $this->as('admin');

        $this->assertMaxQueries(3, fn () => $admin->patchJson("/api/customers/{$ana->id}/codes/{$code->id}", ['branch_name' => ' Mother branch ', 'is_mother' => true])->assertOk());

        $code->refresh();
        $this->assertSame(['Mother branch', true], [$code->branch_name, $code->is_mother]);
        $this->assertNotNull($code->confirmed_at);
        $log = ActivityLog::where('action', 'customer.code_updated')->sole();
        $this->assertEquals([null, 'Mother branch'], [$log->meta['before']['branch_name'], $log->meta['after']['branch_name']]);
        $admin->patchJson("/api/customers/{$ana->id}/codes/{$code->id}", [])->assertStatus(422);
    }

    public function test_removes_a_code_and_logs_it(): void
    {
        $ana = $this->customer();
        $code = $this->code($ana, 'A1', true);
        $admin = $this->as('admin');

        $this->assertMaxQueries(3, fn () => $admin->deleteJson("/api/customers/{$ana->id}/codes/{$code->id}")->assertOk());

        $this->assertSame(0, CustomerBosCode::count());
        $log = ActivityLog::where('action', 'customer.code_removed')->sole();
        $this->assertEquals([$ana->id, 'A1', true], [$log->subject_id, $log->meta['code'], $log->meta['before']['confirmed']]);
    }

    public function test_another_customers_or_a_missing_code_is_a_404_and_writes_nothing(): void
    {
        $ana = $this->customer();
        $zed = $this->customer('Zed Cruz');
        $code = $this->code($zed, 'Z9');
        $admin = $this->as('admin');

        $admin->patchJson("/api/customers/{$ana->id}/codes/{$code->id}", ['confirmed' => true])->assertNotFound();
        $admin->deleteJson("/api/customers/{$ana->id}/codes/{$code->id}")->assertNotFound();
        $admin->deleteJson("/api/customers/{$ana->id}/codes/99999")->assertNotFound();

        $this->assertNull($code->refresh()->confirmed_at);
        $this->assertSame(1, CustomerBosCode::count());
        $this->assertSame(0, ActivityLog::count());
    }

    public function test_only_customers_manage_may_use_it(): void
    {
        $ana = $this->customer();
        $code = $this->code($ana, 'A1');

        foreach (['account_specialist', 'logistics'] as $role) {
            $u = $this->as($role);
            $u->getJson("/api/customers/{$ana->id}/codes")->assertForbidden();
            $u->postJson("/api/customers/{$ana->id}/codes", ['bos_cust_no' => 'X'])->assertForbidden();
            $u->patchJson("/api/customers/{$ana->id}/codes/{$code->id}", ['confirmed' => true])->assertForbidden();
            $u->deleteJson("/api/customers/{$ana->id}/codes/{$code->id}")->assertForbidden();
        }
        $this->assertNull($code->refresh()->confirmed_at);
    }

    public function test_the_list_counts_codes_and_filters_by_them(): void
    {
        $ana = $this->customer();
        $this->code($ana, 'A1', true);
        $this->code($ana, 'A2');
        $zed = $this->customer('Zed Cruz');
        $this->code($zed, 'Z1', true);
        $this->customer('Bo Dela'); // no code
        $admin = $this->as('admin');

        $all = $this->assertMaxQueries(3, fn () => $admin->getJson('/api/customers')->assertOk());
        $this->assertSame([[2, 1], [0, 0], [1, 0]], array_map(fn ($i) => [$i['codes'], $i['unconfirmed']], $all->json('items')));
        $this->assertSame([1, 1, 3], [$all->json('unconfirmed'), $all->json('nocode'), $all->json('all')]);

        $unconfirmed = $this->assertMaxQueries(3, fn () => $admin->getJson('/api/customers?codes=unconfirmed')->assertOk());
        $this->assertSame(['Ana Reyes'], array_column($unconfirmed->json('items'), 'name'));
        $this->assertSame(1, $unconfirmed->json('total'));

        $none = $this->assertMaxQueries(3, fn () => $admin->getJson('/api/customers?codes=none&q=bo')->assertOk());
        $this->assertSame(['Bo Dela'], array_column($none->json('items'), 'name'));
        $this->assertSame([1, 3], [$none->json('total'), $none->json('all')]);
    }
}
