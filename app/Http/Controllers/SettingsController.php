<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Support\SettingRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The Settings screen (slice 13, `settings.view` and `settings.edit`). Six values, each saved on its own (docs/rules.md).
 * Queries: list 2 cold, 1 warm (auth, the settings from the file cache); save 3 (auth, upsert, log).
 * "Before" comes from the cache, so a save on a cold cache answers 409 with `reload` instead of spending a 4th query.
 * Nothing here calls Shopify, BOS or Google: the jobs read the values on their next run.
 */
class SettingsController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['settings' => SettingRules::all()]);
    }

    public function update(Request $request, string $key): JsonResponse
    {
        if (! in_array($key, SettingRules::KEYS, true)) {
            return response()->json(['message' => 'Unknown setting.'], 404);
        }

        $value = SettingRules::clean($key, $request->input('value'));
        if ($value === null) {
            return response()->json(['message' => $this->hint($key), 'errors' => ['value' => [$this->hint($key)]]], 422);
        }

        if (! SettingRules::warm()) {
            return response()->json(['message' => 'Reload the page and try again.', 'reload' => true], 409);
        }

        $before = SettingRules::all()[$key];
        if ($before === $value) {
            return response()->json(['ok' => true, 'changed' => false, 'value' => $value]);
        }

        $me = $request->user();
        DB::table('settings')->upsert(
            [['key' => $key, 'value' => json_encode($value), 'updated_by' => $me->id, 'updated_at' => now()]],
            ['key'], ['value', 'updated_by', 'updated_at'],
        );
        SettingRules::put($key, $value);
        ActivityLog::record('setting.changed', 'user', $me->id, null, ['key' => $key, 'before' => $before, 'after' => $value], $request->ip());

        return response()->json(['ok' => true, 'changed' => true, 'value' => $value]);
    }

    private function hint(string $key): string
    {
        return match ($key) {
            'auto_approve_limit' => 'Enter pesos, 0 or more (0 means no cap).',
            'bos_max_price_per_pc' => 'Enter pesos above 0.',
            'bos_recheck_times' => 'Enter 1 to 6 times like 08:00.',
            'bos_recheck_days' => 'Enter a whole number of days, 1 to 60.',
            default => 'Choose on or off.',
        };
    }
}
