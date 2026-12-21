<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Setting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SetSetting extends Command
{
    protected $signature = 'vouchify:set-setting {key : bos_price_check_on, bos_max_price_per_pc, bos_recheck_times, bos_recheck_days or sheet_sync_on} {value : on|off, pesos, 08:00,13:00, or days}';

    protected $description = 'Change a BOS check setting (until the Settings screen exists)';

    public function handle(): int
    {
        $key = $this->argument('key');
        $raw = trim((string) $this->argument('value'));

        $value = match ($key) {
            'bos_price_check_on', 'sheet_sync_on' => in_array(strtolower($raw), ['on', 'off'], true) ? strtolower($raw) === 'on' : null,
            'bos_max_price_per_pc' => preg_match('/^\d{1,6}(\.\d{1,2})?$/', $raw) && bccomp($raw, '0', 2) > 0 ? bcadd($raw, '0', 2) : null,
            'bos_recheck_times' => $this->times($raw),
            'bos_recheck_days' => ctype_digit($raw) && $raw >= 1 && $raw <= 60 ? (int) $raw : null,
            default => null,
        };

        if ($value === null) {
            $this->error("Cannot set '{$key}' to '{$raw}'. Keys: bos_price_check_on (on|off), bos_max_price_per_pc (pesos above 0), bos_recheck_times (up to 6 times like 08:00,13:00), bos_recheck_days (1 to 60), sheet_sync_on (on|off).");

            return self::FAILURE;
        }

        DB::transaction(function () use ($key, $value) {
            $setting = Setting::firstOrNew(['key' => $key], ['value' => Setting::DEFAULTS[$key]]);
            $before = $setting->exists ? $setting->value : Setting::DEFAULTS[$key];
            $setting->value = $value;
            $setting->save();

            ActivityLog::record('setting.changed', 'system', meta: ['key' => $key, 'before' => $before, 'after' => $value]);
        });

        $this->info("{$key} is now ".json_encode($value).'.');

        return self::SUCCESS;
    }

    /** @return list<string>|null sorted, unique HH:MM times, or null when any is not a time */
    private function times(string $raw): ?array
    {
        $times = array_unique(array_map('trim', explode(',', $raw)));
        foreach ($times as $t) {
            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) {
                return null;
            }
        }
        sort($times);

        return count($times) >= 1 && count($times) <= 6 ? array_values($times) : null;
    }
}
