<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Setting;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SetSettingCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_changes_the_bos_settings_and_logs_before_and_after(): void
    {
        $this->seed(SettingSeeder::class);

        $this->artisan('vouchify:set-setting', ['key' => 'bos_price_check_on', 'value' => 'off'])->assertSuccessful();
        $this->artisan('vouchify:set-setting', ['key' => 'bos_max_price_per_pc', 'value' => '75.5'])->assertSuccessful();
        $this->artisan('vouchify:set-setting', ['key' => 'bos_recheck_times', 'value' => '13:00, 06:30'])->assertSuccessful();
        $this->artisan('vouchify:set-setting', ['key' => 'bos_recheck_days', 'value' => '3'])->assertSuccessful();

        $this->assertSame([false, '75.50', ['06:30', '13:00'], 3], [
            Setting::find('bos_price_check_on')->value, Setting::find('bos_max_price_per_pc')->value,
            Setting::find('bos_recheck_times')->value, Setting::find('bos_recheck_days')->value,
        ]);
        $log = ActivityLog::where('action', 'setting.changed')->orderBy('id')->first();
        $this->assertSame(['key' => 'bos_price_check_on', 'before' => true, 'after' => false], $log->meta);
    }

    public function test_it_refuses_bad_values_and_unknown_keys(): void
    {
        $this->seed(SettingSeeder::class);

        foreach ([['bos_price_check_on', 'maybe'], ['bos_max_price_per_pc', '0'], ['bos_max_price_per_pc', '-5'],
            ['bos_recheck_times', '25:00'], ['bos_recheck_times', ''], ['bos_recheck_days', '0'], ['bos_recheck_days', '99'], ['shopify_customers_since', 'x'], ['auto_approve_limit', '-1'], ['max_voucher_amount', '0'], ['max_claim_pcs', '100001']] as [$key, $value]) {
            $this->artisan('vouchify:set-setting', ['key' => $key, 'value' => $value])->assertFailed();
        }

        $this->assertSame(0, ActivityLog::count());
        $this->assertSame('50.00', Setting::find('bos_max_price_per_pc')->value);
    }
}
