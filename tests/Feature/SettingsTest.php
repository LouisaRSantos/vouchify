<?php

namespace Tests\Feature;

use App\Http\Controllers\SettingsController;
use App\Models\ActivityLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SyncRun;
use App\Models\User;
use App\Support\SettingRules;
use Database\Seeders\RoleAndPermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** The Settings screen (slice 13): GET /settings, GET /api/settings, PUT /api/settings/{key}. */
class SettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(SettingSeeder::class);
    }

    private function as(string $role): static
    {
        $who = User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
        Role::cached($who->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $who->id]);
    }

    public function test_the_shell_costs_one_query_and_only_admins_open_it(): void
    {
        $admin = $this->as('admin');
        $this->assertMaxQueries(1, fn () => $admin->get('/settings')->assertOk());

        $this->as('account_specialist')->get('/settings')->assertForbidden();
        $this->as('logistics')->getJson('/api/settings')->assertForbidden();
        $this->as('logistics')->putJson('/api/settings/bos_recheck_days', ['value' => 3])->assertForbidden();
    }

    public function test_the_preview_settings_save_an_email_or_nothing(): void
    {
        $admin = $this->as('admin');
        $admin->getJson('/api/settings'); // warm

        $admin->putJson('/api/settings/preview_customer', ['value' => 'not an email'])->assertStatus(422)->assertJsonPath('message', 'Enter an email address, or leave it empty.');
        $this->assertMaxQueries(3, fn () => $admin->putJson('/api/settings/preview_customer', ['value' => 'Gabriel@Example.com'])->assertOk()->assertJsonPath('value', 'gabriel@example.com'));
        $admin->putJson('/api/settings/preview_tester', ['value' => ''])->assertOk()->assertJsonPath('value', '');
        $admin->putJson('/api/settings/preview_on', ['value' => true])->assertOk()->assertJsonPath('value', true);
    }

    public function test_the_order_history_takes_2_to_36_months_and_a_switch_for_every_order(): void
    {
        $admin = $this->as('admin');
        $admin->getJson('/api/settings'); // warm

        $admin->putJson('/api/settings/orders_history_months', ['value' => '40'])->assertStatus(422)->assertJsonPath('message', 'Enter a whole number of months, 2 to 36.');
        $this->assertMaxQueries(3, fn () => $admin->putJson('/api/settings/orders_history_months', ['value' => '6'])->assertOk()->assertJsonPath('value', 6));
        $admin->putJson('/api/settings/orders_history_all', ['value' => true])->assertOk()->assertJsonPath('value', true);
    }

    public function test_a_cache_written_before_a_new_setting_existed_is_rebuilt_not_read_short(): void
    {
        $admin = $this->as('admin');
        $admin->getJson('/api/settings'); // warm
        Cache::forever('settings:editable', array_diff_key(SettingRules::all(), ['preview_customer' => 1])); // as before the deploy

        $admin->putJson('/api/settings/preview_customer', ['value' => 'a@b.ph'])->assertStatus(409)->assertJsonPath('reload', true); // was a 500
        $this->assertMaxQueries(3, fn () => $admin->getJson('/api/settings')->assertOk()->assertJsonPath('settings.preview_customer', ''));
        $admin->putJson('/api/settings/preview_customer', ['value' => 'a@b.ph'])->assertOk()->assertJsonPath('value', 'a@b.ph');
    }

    public function test_the_order_sync_minutes_save_within_15_to_1440_and_change_the_run_wording(): void
    {
        $admin = $this->as('admin');
        $admin->getJson('/api/settings'); // warm

        $admin->putJson('/api/settings/orders_sync_minutes', ['value' => '14'])->assertStatus(422)->assertJsonPath('message', 'Enter a whole number, 15 to 1440.');
        $this->assertMaxQueries(3, fn () => $admin->putJson('/api/settings/orders_sync_minutes', ['value' => '1440'])->assertOk()->assertJsonPath('value', 1440));
        $admin->putJson('/api/settings/orders_sync_on', ['value' => false])->assertOk();

        $r = $this->assertMaxQueries(2, fn () => $admin->getJson('/api/settings')->assertOk());
        $this->assertSame('Once a day', collect($r->json('jobs'))->firstWhere('key', 'orders')['when']);
        $this->assertSame([1440, false], [Setting::find('orders_sync_minutes')->value, Setting::find('orders_sync_on')->value]);
        $this->assertSame(['Every 15 minutes', 'Every 2 hours', 'Every 90 minutes'], array_map(SettingsController::every(...), [15, 120, 90]));
    }

    public function test_the_list_has_the_twenty_four_values_and_costs_3_queries_cold_2_warm(): void
    {
        $admin = $this->as('admin');
        $r = $this->assertMaxQueries(3, fn () => $admin->getJson('/api/settings')->assertOk());
        $r->assertJsonPath('settings.auto_approve_limit', '0.00')->assertJsonPath('settings.bos_recheck_times', ['08:00', '13:00'])->assertJsonPath('can.edit', true);
        $this->assertSame(24, count($r->json('settings')));
        $this->assertArrayNotHasKey('returned_reminder_days', $r->json('settings'));

        $this->assertMaxQueries(2, fn () => $admin->getJson('/api/settings')->assertOk());
    }

    public function test_jobs_show_their_last_run_and_connections_follow_the_runs(): void
    {
        $admin = $this->as('admin');
        $none = $admin->getJson('/api/settings');
        $this->assertSame(10, count($none->json('jobs')));
        $none->assertJsonPath('connections.shopify.last', null)->assertJsonPath('connections.erp.last', null);
        $job = fn ($r, $key) => collect($r->json('jobs'))->firstWhere('key', $key);
        $this->assertNull($job($none, 'usage')['last']);
        $this->assertFalse($job($none, 'email')['recorded']);
        $this->assertSame('sheet_sync_on', $job($none, 'sheet')['switch']);
        $this->assertSame(['orders_sync_on', 'Every hour', true, true], [$job($none, 'orders')['switch'], $job($none, 'orders')['when'], $job($none, 'orders')['recorded'], $job($none, 'orders')['runnable']]);

        SyncRun::create(['type' => 'shopify_usage', 'status' => 'done', 'started_at' => now()->subHour(), 'finished_at' => now()->subHour()]);
        SyncRun::create(['type' => 'shopify_usage', 'status' => 'failed', 'started_at' => now()->subMinutes(5), 'finished_at' => now(), 'error' => 'secret detail']);
        SyncRun::create(['type' => 'erp_recheck', 'status' => 'done', 'started_at' => now()->subMinutes(30), 'finished_at' => now()]);
        SyncRun::create(['type' => 'erp_check', 'status' => 'done', 'started_at' => now()->subMinutes(2), 'finished_at' => now()]);

        $r = $admin->getJson('/api/settings');
        $this->assertSame('failed', $job($r, 'usage')['last']['status']);
        $r->assertJsonPath('connections.shopify.last.status', 'failed')->assertJsonPath('connections.erp.last.status', 'done');
        $this->assertSame('done', $job($r, 'check_dr')['last']['status']);
        $this->assertStringNotContainsString('secret detail', $r->getContent());
        $this->assertSame(['read_customers', 'read_orders', 'read_all_orders', 'write_discounts'], $r->json('connections.shopify.scopes'));
        $this->assertNull($r->json('connections.shopify.all_orders')); // no Shopify Test yet
    }

    public function test_a_viewer_sees_the_screen_but_cannot_save(): void
    {
        Role::where('code', 'logistics')->first()->permissions()->attach(Permission::where('code', 'settings.view')->value('id'));
        Cache::flush();
        $viewer = $this->as('logistics');

        $viewer->get('/settings')->assertOk();
        $viewer->getJson('/api/settings')->assertOk()->assertJsonPath('can.edit', false);
        $viewer->putJson('/api/settings/bos_recheck_days', ['value' => 3])->assertForbidden();
    }

    public function test_a_save_costs_3_queries_keeps_money_as_text_and_logs_before_and_after(): void
    {
        $admin = $this->as('admin');
        $admin->getJson('/api/settings'); // warms the cache

        $r = $this->assertMaxQueries(3, fn () => $admin->putJson('/api/settings/auto_approve_limit', ['value' => '500.5'])->assertOk());

        $r->assertJsonPath('value', '500.50')->assertJsonPath('changed', true);
        $this->assertSame('500.50', Setting::find('auto_approve_limit')->value);
        $log = ActivityLog::where('action', 'setting.changed')->sole();
        $this->assertSame(['key' => 'auto_approve_limit', 'before' => '0.00', 'after' => '500.50'], $log->meta);
        $this->assertSame('user', $log->actor_type);
        $this->assertSame('500.50', $admin->getJson('/api/settings')->json('settings.auto_approve_limit'));
    }

    public function test_every_setting_saves_and_a_second_save_stays_warm(): void
    {
        $admin = $this->as('admin');
        $admin->getJson('/api/settings');

        foreach ([['bos_price_check_on', false], ['bos_max_price_per_pc', '75'], ['bos_recheck_times', ['13:00', '06:30']], ['bos_recheck_days', 3], ['sheet_sync_on', true], ['max_voucher_amount', '25000.5'], ['max_claim_pcs', 100000]] as [$key, $value]) {
            $this->assertMaxQueries(3, fn () => $admin->putJson("/api/settings/{$key}", ['value' => $value])->assertOk());
        }

        $this->assertSame([false, '75.00', ['06:30', '13:00'], 3, true], [
            Setting::find('bos_price_check_on')->value, Setting::find('bos_max_price_per_pc')->value,
            Setting::find('bos_recheck_times')->value, Setting::find('bos_recheck_days')->value, Setting::find('sheet_sync_on')->value,
        ]);
        $this->assertSame(['25000.50', 100000], [Setting::find('max_voucher_amount')->value, Setting::find('max_claim_pcs')->value]);
        $this->assertSame(7, ActivityLog::where('action', 'setting.changed')->count());
    }

    public function test_the_same_value_changes_and_logs_nothing(): void
    {
        $admin = $this->as('admin');
        $admin->getJson('/api/settings');

        $admin->putJson('/api/settings/bos_recheck_days', ['value' => 7])->assertOk()->assertJsonPath('changed', false);

        $this->assertSame(0, ActivityLog::count());
    }

    public function test_bad_values_and_unknown_keys_are_refused_without_a_write(): void
    {
        $admin = $this->as('admin');
        $admin->getJson('/api/settings');

        foreach ([['auto_approve_limit', '-1'], ['auto_approve_limit', 'abc'], ['bos_max_price_per_pc', '0'], ['bos_recheck_times', []], ['bos_recheck_times', ['25:00']],
            ['bos_recheck_times', ['01:00', '02:00', '03:00', '04:00', '05:00', '06:00', '07:00']], ['bos_recheck_days', 0], ['bos_recheck_days', 61], ['max_voucher_amount', '0'], ['max_voucher_amount', '123456789'], ['max_claim_pcs', 0], ['max_claim_pcs', 100001], ['max_claim_pcs', '30.5'], ['sheet_sync_on', 'maybe']] as [$key, $value]) {
            $admin->putJson("/api/settings/{$key}", ['value' => $value])->assertStatus(422)->assertJsonStructure(['message', 'errors' => ['value']]);
        }
        $admin->putJson('/api/settings/returned_reminder_days', ['value' => 3])->assertNotFound();
        $admin->putJson('/api/settings/shopify_customers_since', ['value' => 'x'])->assertNotFound();

        $this->assertSame(0, ActivityLog::count());
        $this->assertSame('50.00', Setting::find('bos_max_price_per_pc')->value);
    }

    public function test_a_save_on_a_cold_cache_asks_for_a_reload_instead_of_a_4th_query(): void
    {
        $admin = $this->as('admin');

        $admin->putJson('/api/settings/bos_recheck_days', ['value' => 3])->assertStatus(409)->assertJsonPath('reload', true);

        $this->assertSame(7, Setting::find('bos_recheck_days')->value);
    }

    public function test_the_command_refreshes_what_the_screen_shows(): void
    {
        $admin = $this->as('admin');
        $admin->getJson('/api/settings');

        $this->artisan('vouchify:set-setting', ['key' => 'auto_approve_limit', 'value' => '250'])->assertSuccessful();

        $this->assertSame('250.00', $admin->getJson('/api/settings')->json('settings.auto_approve_limit'));
    }

    public function test_only_admin_holds_settings_by_default_and_the_page_is_in_the_nav(): void
    {
        $this->assertSame(['Admin'], Role::whereHas('permissions', fn ($q) => $q->where('code', 'settings.edit'))->pluck('name')->all());
        $this->assertContains('settings', $this->as('admin')->getJson('/api/me')->json('pages.*.key'));
        $this->assertNotContains('settings', $this->as('logistics')->getJson('/api/me')->json('pages.*.key'));
    }
}
