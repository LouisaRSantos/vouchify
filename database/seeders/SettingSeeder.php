<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingSeeder extends Seeder
{
    /** @var array<string, mixed> key => starting value */
    private const DEFAULTS = [
        // Peso amount as a decimal string. Money is never a float.
        'auto_approve_limit' => '0.00',
        'returned_reminder_days' => 14,
    ];

    /**
     * Safe to run twice: only missing settings are added, so a value an admin changed stays.
     */
    public function run(): void
    {
        foreach (self::DEFAULTS as $key => $value) {
            Setting::firstOrCreate(['key' => $key], ['value' => $value]);
        }
    }
}
