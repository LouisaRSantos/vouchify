<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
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

    public function test_the_list_has_the_six_values_and_costs_2_queries_cold_1_warm(): void
    {
        $admin = $this->as('admin');
        $r = $this->assertMaxQueries(2, fn () => $admin->getJson('/api/settings')->assertOk());
        $r->assertJsonPath('settings.auto_approve_limit', '0.00')->assertJsonPath('settings.bos_recheck_times', ['08:00', '13:00']);
        $this->assertSame(6, count($r->json('settings')));
        $this->assertArrayNotHasKey('returned_reminder_days', $r->json('settings'));

        $this->assertMaxQueries(1, fn () => $admin->getJson('/api/settings')->assertOk());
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

        foreach ([['bos_price_check_on', false], ['bos_max_price_per_pc', '75'], ['bos_recheck_times', ['13:00', '06:30']], ['bos_recheck_days', 3], ['sheet_sync_on', true]] as [$key, $value]) {
            $this->assertMaxQueries(3, fn () => $admin->putJson("/api/settings/{$key}", ['value' => $value])->assertOk());
        }

        $this->assertSame([false, '75.00', ['06:30', '13:00'], 3, true], [
            Setting::find('bos_price_check_on')->value, Setting::find('bos_max_price_per_pc')->value,
            Setting::find('bos_recheck_times')->value, Setting::find('bos_recheck_days')->value, Setting::find('sheet_sync_on')->value,
        ]);
        $this->assertSame(5, ActivityLog::where('action', 'setting.changed')->count());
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
            ['bos_recheck_times', ['01:00', '02:00', '03:00', '04:00', '05:00', '06:00', '07:00']], ['bos_recheck_days', 0], ['bos_recheck_days', 61], ['sheet_sync_on', 'maybe']] as [$key, $value]) {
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

    public function test_only_admin_holds_settings_manage_by_default_and_the_page_is_in_the_nav(): void
    {
        $this->assertSame(['Admin'], Role::whereHas('permissions', fn ($q) => $q->where('code', 'settings.manage'))->pluck('name')->all());
        $this->assertContains('settings', $this->as('admin')->getJson('/api/me')->json('pages.*.key'));
        $this->assertNotContains('settings', $this->as('logistics')->getJson('/api/me')->json('pages.*.key'));
    }
}
