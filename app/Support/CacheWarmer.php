<?php

namespace App\Support;

use App\Models\IssueType;
use App\Models\ReturnReason;
use App\Models\Role;
use Illuminate\Support\Facades\Cache;

/**
 * A page never fills a cache (docs/optimization.md, Caches): the forever caches that requests read (role permissions, the Admin role's
 * id, issue types, return reasons, settings) are filled here, every minute from the scheduler and by `php artisan vouchify:warm-cache`
 * after a deploy or a cache clear. Only what is missing is read: 0 queries when everything is warm, 5 or 6 when all is cold.
 */
class CacheWarmer
{
    /** @return list<string> what it filled */
    public static function run(): array
    {
        $filled = [];
        if ($n = Role::warmCache()) {
            $filled[] = "{$n} roles";
        }
        if (! Cache::has('role:admin_id')) {
            Role::adminId();
            $filled[] = 'admin role id';
        }
        if (! Cache::has('role:customer_id')) {
            Role::customerId();
            $filled[] = 'customer role id';
        }
        foreach (['issue types' => IssueType::class, 'return reasons' => ReturnReason::class] as $name => $model) {
            if ($model::cachedOrNull() === null) {
                $model::cached();
                $filled[] = $name;
            }
        }
        // a deploy that adds a setting key finds the old cache without it: rebuild it then
        if (! SettingRules::warm() || array_diff(SettingRules::KEYS, array_keys(SettingRules::all()))) {
            SettingRules::forget();
            SettingRules::all();
            $filled[] = 'settings';
        }

        return $filled;
    }
}
