<?php

namespace App\Http\Controllers;

use App\Jobs\RunJobNow;
use App\Jobs\TestConnection;
use App\Models\ActivityLog;
use App\Models\Setting;
use App\Models\SyncRun;
use App\Support\SettingRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The Settings screen (slices 13 and 20, `settings.view` and `settings.edit`). Six values, each saved on its own (docs/rules.md).
 * Queries: list 3 cold, 2 warm (auth, the settings from the file cache, the latest run of each job type); save 3 (auth, upsert, log).
 * "Before" comes from the cache, so a save on a cold cache answers 409 with `reload` instead of spending a 4th query.
 * Nothing here calls Shopify, BOS or Google: the jobs read the values on their next run.
 */
class SettingsController extends Controller
{
    /** [key, name, when it runs, sync_runs types it writes (empty: it writes none), the setting that switches it] */
    private const JOBS = [
        ['check_dr', 'Check DR in BOS', 'Every minute, and at the recheck times', ['erp_check', 'erp_recheck'], null],
        ['voucher', 'Create Shopify voucher', 'Every minute', ['shopify_voucher'], null],
        ['email', 'Send customer emails', 'Every minute', [], null],
        ['cover', 'Cover RA requests', 'Every minute', [], null],
        ['usage', 'Sync voucher usage', 'Every hour', ['shopify_usage'], null],
        ['customers', 'Refresh Shopify customers', 'Every night, 2:00 AM', ['shopify_customers'], null],
        ['items', 'Sync items from BOS', 'Every night, 2:30 AM', ['items'], null],
        ['sheet', 'Copy old sheet rows', 'Every 5 minutes', ['sheet_import', 'sheet_write'], 'sheet_sync_on'],
        ['orders', 'Sync Shopify orders', null, ['shopify_orders'], 'orders_sync_on'], // when: from `orders_sync_minutes` (slice 34a-2)
        ['drs', 'Find order deliveries in BOS', 'Every hour', ['order_drs'], 'drs_sync_on'], // slice 34c
    ];

    /** What Run now says when the job's switch is off. */
    private const OFF = ['sheet' => 'Turn the sheet copy on first.', 'orders' => 'Turn the order sync on first.', 'drs' => 'Turn the delivery check on first.'];

    /** The scopes granted to the Vouchify app (docs/shopify.md), until a Shopify Test reports the live list. Public facts, never a secret. */
    private const SCOPES = ['read_customers', 'read_orders', 'read_all_orders', 'write_discounts'];

    public function index(Request $request): JsonResponse
    {
        // the latest run of each job type, in one query; nothing here calls Shopify or BOS
        $types = array_values(array_unique([...array_merge(...array_column(self::JOBS, 3)), 'test_shopify', 'test_erp', 'test_bos_api']));
        $latest = SyncRun::whereIn('id', SyncRun::selectRaw('max(id)')->whereIn('type', $types)->groupBy('type'))->get()->keyBy('type');
        $last = fn (array $of) => collect($of)->map(fn ($t) => $latest[$t] ?? null)->filter()->sortByDesc('started_at')->first();
        $run = fn (?SyncRun $r) => $r ? ['at' => $r->started_at->toIso8601String(), 'status' => $r->status] : null;

        // a connection shows its newest sign: a job that used it or a test of it
        $shopify = $last(['shopify_voucher', 'shopify_usage', 'shopify_customers', 'shopify_orders', 'test_shopify']);
        $settings = SettingRules::all();
        $erp = $last(['erp_check', 'erp_recheck', 'test_erp']);
        $scopes = ($latest['test_shopify'] ?? null)?->status === 'done' ? ($latest['test_shopify']->counts['scopes'] ?? null) : null;

        return response()->json([
            'settings' => $settings,
            'can' => ['edit' => $request->user()->can('settings.edit'), 'run' => $request->user()->can('settings.run')], // cached permissions: no query
            'jobs' => array_map(fn ($j) => [
                'key' => $j[0], 'name' => $j[1], 'when' => $j[2] ?? self::every($settings['orders_sync_minutes'] ?? Setting::DEFAULTS['orders_sync_minutes']), 'recorded' => $j[3] !== [], 'switch' => $j[4], 'runnable' => isset(RunJobNow::JOBS[$j[0]]),
                'last' => $run($last($j[3])),
            ], self::JOBS),
            'connections' => [
                // the latest passed Test names the scopes Shopify gives now; `all_orders` null: not tested yet (slice 34h)
                'shopify' => ['last' => $run($shopify), 'shop' => config('services.shopify.shop'), 'version' => config('services.shopify.api_version'),
                    'scopes' => $scopes ?? self::SCOPES, 'all_orders' => $scopes === null ? null : in_array('read_all_orders', $scopes, true)],
                'erp' => ['last' => $run($erp)],
                // the remittance API (slice 34c): `set` false until its URL and key are in the config; never the key itself
                'bos_api' => ['last' => $run($last(['order_drs', 'test_bos_api'])), 'set' => (bool) (config('services.azure_ra.url') && config('services.azure_ra.key'))],
            ],
        ]);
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

        // test email needs its address: not on without one, and the address is not emptied while on
        if ($key === 'test_mail_on' && $value && SettingRules::all()['test_mail_to'] === '') {
            return response()->json(['message' => 'Enter the test address first.'], 422);
        }
        if ($key === 'test_mail_to' && $value === '' && SettingRules::all()['test_mail_on']) {
            return response()->json(['message' => 'Turn the switch off before emptying this.'], 422);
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

    /**
     * POST /api/settings/connections/{name}/test (settings.run): asks for a test of `shopify`, `erp` or `bos_api`. Nothing is called here: it logs
     * who asked and puts `TestConnection` on the queue (the cron's queue:work runs it within about a minute). 3 queries (auth, log, the
     * queue row). A second click within 60 seconds is answered 202 `queued: false` with no write: the lock lives in the file cache.
     */
    public function test(Request $request, string $name): JsonResponse
    {
        if (! in_array($name, TestConnection::NAMES, true)) {
            return response()->json(['message' => 'Unknown connection.'], 404);
        }
        if (! Cache::add("settings-test-queued:{$name}", 1, 60)) {
            return response()->json(['queued' => false, 'message' => 'A test is already on its way.'], 202);
        }

        ActivityLog::record('settings.test_requested', 'user', $request->user()->id, null, ['connection' => $name], $request->ip());
        TestConnection::dispatch($name);

        return response()->json(['queued' => true], 202);
    }

    /**
     * POST /api/settings/jobs/{key}/run (settings.run): asks for one run of `usage`, `customers`, `items`, `sheet`, `orders` or `drs`. Nothing runs here:
     * it logs who asked and puts `RunJobNow` on the queue (the cron's queue:work runs it within about a minute). 3 queries (auth, log, the queue row).
     * `sheet`, `orders` and `drs` do nothing while their switch is off, so they are refused (422) then, and a cold settings cache answers 409 `reload` rather than
     * spend a 4th query. A second click on the same job within 60 seconds is answered 202 `queued: false` with no write.
     */
    public function run(Request $request, string $key): JsonResponse
    {
        if (! isset(RunJobNow::JOBS[$key])) {
            return response()->json(['message' => 'Unknown job.'], 404);
        }
        if ($switch = collect(self::JOBS)->firstWhere(0, $key)[4]) {
            if (! SettingRules::warm()) {
                return response()->json(['message' => 'Reload the page and try again.', 'reload' => true], 409);
            }
            if (! SettingRules::all()[$switch]) {
                return response()->json(['message' => self::OFF[$key]], 422);
            }
        }
        if (! Cache::add("settings-run-queued:{$key}", 1, 60)) {
            return response()->json(['queued' => false, 'message' => 'A run is already on its way.'], 202);
        }

        ActivityLog::record('settings.job_requested', 'user', $request->user()->id, null, ['job' => $key], $request->ip());
        RunJobNow::dispatch($key);

        return response()->json(['queued' => true], 202);
    }

    /** "Every hour", "Every 15 minutes", "Every 2 hours", "Once a day": how often the order sync runs. */
    public static function every(int $minutes): string
    {
        return match (true) {
            $minutes === 1440 => 'Once a day',
            $minutes === 60 => 'Every hour',
            $minutes % 60 === 0 => 'Every '.($minutes / 60).' hours',
            default => "Every {$minutes} minutes",
        };
    }

    private function hint(string $key): string
    {
        return match ($key) {
            'auto_approve_limit' => 'Enter pesos, 0 or more (0 means no cap).',
            'bos_max_price_per_pc', 'max_voucher_amount', 'voucher_flag_amount' => 'Enter pesos above 0.',
            'bos_recheck_times' => 'Enter 1 to 6 times like 08:00.',
            'bos_recheck_days', 'invite_valid_days' => 'Enter a whole number of days, 1 to 60.',
            'report_window_days' => 'Enter a whole number of days, 1 to 365.',
            'orders_history_months' => 'Enter a whole number of months, 2 to 36.',
            'preview_tester', 'preview_customer', 'test_mail_to' => 'Enter an email address, or leave it empty.',
            default => isset(SettingRules::RANGES[$key]) ? 'Enter a whole number, '.SettingRules::RANGES[$key][0].' to '.SettingRules::RANGES[$key][1].'.' : 'Choose on or off.',
        };
    }
}
