<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Setting;
use App\Support\SettingRules;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SetSetting extends Command
{
    protected $signature = 'vouchify:set-setting {key : auto_approve_on, auto_approve_limit, max_voucher_amount, voucher_flag_amount, max_claim_pcs, bos_price_check_on, bos_max_price_per_pc, bos_recheck_times, bos_recheck_days, invite_valid_days, reset_code_minutes, reset_code_tries, reset_resend_seconds, reset_codes_per_hour, notifications_poll_seconds, sheet_sync_on, sheet_two_way_on, orders_sync_on, orders_sync_minutes, orders_history_months, orders_history_all, report_window_on, report_window_days, preview_on, preview_tester, preview_customer, test_mail_to or test_mail_on} {value : on|off, pesos, 08:00,13:00, days, minutes, months or an email}';

    protected $description = 'Change a setting from the command line (the Settings screen does the same)';

    public function handle(): int
    {
        $key = $this->argument('key');
        $raw = trim((string) $this->argument('value'));

        $value = SettingRules::clean($key, $raw);

        if ($value === null) {
            $this->error("Cannot set '{$key}' to '{$raw}'. Keys: auto_approve_on (on|off), auto_approve_limit (pesos, 0 = no cap), max_voucher_amount (pesos above 0), voucher_flag_amount (pesos above 0), max_claim_pcs (1 to 100000), bos_price_check_on (on|off), bos_max_price_per_pc (pesos above 0), bos_recheck_times (up to 6 times like 08:00,13:00), bos_recheck_days (1 to 60), invite_valid_days (1 to 60), reset_code_minutes (1 to 60), reset_code_tries (1 to 10), reset_resend_seconds (0 to 600), reset_codes_per_hour (1 to 20), notifications_poll_seconds (15 to 600), sheet_sync_on (on|off), sheet_two_way_on (on|off), orders_sync_on (on|off), orders_sync_minutes (15 to 1440), orders_history_months (2 to 36), orders_history_all (on|off), report_window_on (on|off), report_window_days (1 to 365), preview_on (on|off), preview_tester and preview_customer (an email, or \"\" for none), test_mail_to (an email), test_mail_on (on|off).");

            return self::FAILURE;
        }

        DB::transaction(function () use ($key, $value) {
            $setting = Setting::firstOrNew(['key' => $key], ['value' => Setting::DEFAULTS[$key]]);
            $before = $setting->exists ? $setting->value : Setting::DEFAULTS[$key];
            $setting->value = $value;
            $setting->save();

            ActivityLog::record('setting.changed', 'system', meta: ['key' => $key, 'before' => $before, 'after' => $value]);
        });
        SettingRules::forget();

        $this->info("{$key} is now ".json_encode($value).'.');

        return self::SUCCESS;
    }
}
