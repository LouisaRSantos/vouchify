<?php

namespace App\Jobs;

use App\Models\Setting;
use App\Models\SyncRun;
use App\Support\ApiLog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Finds the DRs behind each shipped Shopify order and when BOS says they arrived (slice 34c, docs/rules.md, Orders). Scheduler, hourly,
 * inline. Only reads: the remittance-advice API (`services.azure_ra`, po_no = the CRS number) gives an order's DR numbers, then one
 * `net_delivered` query gives each DR's received date and delivered value. Does nothing (no call, no run row) while `drs_sync_on` is off,
 * while the API is not configured, or when no order is due.
 * Due: shipped, not cancelled, not complete, shipped WAIT_DAYS ago or more, last asked RECHECK_HOURS ago or more, and shipped within
 * STOP_DAYS (an order never asked is asked once, however old). `force` (Run now) skips the two waits, never the switch.
 * An order is complete once its delivered value reaches the Shopify subtotal (TOLERANCE): it is never asked again.
 */
class SyncOrderDrs
{
    public const BATCH = 25; // orders per API call: 50 has hit the API's 30 s timeout

    public const MAX = 200; // orders per run

    public const WAIT_DAYS = 3; // the remittance advice is about a week behind the shipping

    public const RECHECK_HOURS = 6;

    public const STOP_DAYS = 60;

    private const TOLERANCE = '0.995'; // BOS prices can differ a little from Shopify's

    /** @param bool $force skip the waits (Run now); the off switch still holds */
    public function __construct(public bool $force = false) {}

    public function handle(): void
    {
        $on = Setting::where('key', 'drs_sync_on')->value('value') ?? Setting::DEFAULTS['drs_sync_on'];
        if (! $on || ! config('services.azure_ra.url') || ! config('services.azure_ra.key')) {
            return;
        }

        $now = now();
        $orders = DB::table('orders')->whereNotNull('fulfilled_at')->whereNull('cancelled_at')->where('drs_complete', false)
            ->where(fn ($q) => $q->whereNull('drs_checked_at')->orWhere('fulfilled_at', '>=', $now->copy()->subDays(self::STOP_DAYS)))
            ->when(! $this->force, fn ($q) => $q->where('fulfilled_at', '<=', $now->copy()->subDays(self::WAIT_DAYS))
                ->where(fn ($w) => $w->whereNull('drs_checked_at')->orWhere('drs_checked_at', '<=', $now->copy()->subHours(self::RECHECK_HOURS))))
            ->orderByDesc('fulfilled_at')->limit(self::MAX)->pluck('subtotal', 'name');
        if ($orders->isEmpty()) {
            return;
        }

        $run = SyncRun::create(['type' => 'order_drs', 'status' => 'running', 'started_at' => $now]);
        $c = ['orders' => $orders->count(), 'calls' => 0, 'failed_calls' => 0, 'drs' => 0, 'delivered' => 0, 'complete' => 0];

        try {
            // 1. the DR numbers, a batch of orders per call; a failed batch is left for the next run
            $asked = [];
            $drs = []; // order name => [dr_no, ...]
            foreach (array_chunk($orders->keys()->all(), self::BATCH) as $names) {
                $c['calls']++;
                try {
                    foreach ($this->ask($names) as $row) {
                        if (isset($row['pO_No'], $row['dR_Number']) && $row['dR_Number'] !== '') {
                            $drs[$row['pO_No']][$row['dR_Number']] = $row['dR_Number'];
                        }
                    }
                    array_push($asked, ...$names);
                } catch (Throwable) {
                    $c['failed_calls']++;
                }
            }
            if (! $asked) {
                throw new RuntimeException('Every call to the remittance API failed.');
            }

            // 2. one BOS read for every DR found: its received date and delivered value
            $all = array_values(array_merge([], ...array_values(array_map('array_values', $drs))));
            $bos = $all ? ApiLog::run('erp', 'DR deliveries', 'SELECT net_delivered WHERE dr_no IN (…)', ['dr_count' => count($all), 'first' => array_slice($all, 0, 5)],
                fn () => DB::connection('erp')->table('net_delivered')->whereIn('dr_no', $all)->groupBy('dr_no')
                    ->selectRaw('dr_no, max(dr_received_date) as received, sum(dr_unit_price * (coalesce(dr_net_qty, 0) + coalesce(dr_ret_qty, 0))) as value')
                    ->get()->keyBy('dr_no'),
                fn ($rows) => ['rows' => $rows->count()]) : collect();

            // 3. save the DRs and each order's dates; a date after today is not a delivery yet
            $today = $now->toDateString();
            $rows = [];
            foreach ($drs as $name => $list) {
                if (! $orders->has($name)) {
                    continue; // the API answers only what was asked; ignore anything else
                }
                $dates = [];
                $value = '0';
                foreach ($list as $dr) {
                    $b = $bos[$dr] ?? null;
                    $day = $b && $b->received && substr((string) $b->received, 0, 10) <= $today ? substr((string) $b->received, 0, 10) : null;
                    $worth = $day ? bcadd((string) ($b->value ?? '0'), '0', 2) : '0.00';
                    $rows[] = ['shopify_order_name' => $name, 'dr_no' => mb_substr($dr, 0, 50), 'received_on' => $day, 'delivered_value' => $worth, 'fetched_at' => $now];
                    if ($day) {
                        $dates[] = $day;
                        $value = bcadd($value, $worth, 2);
                    }
                }
                $complete = $dates && bccomp($value, bcmul((string) $orders[$name], self::TOLERANCE, 2), 2) >= 0;
                DB::table('orders')->where('name', $name)->update([
                    'delivered_on' => $dates ? min($dates) : null, 'last_delivered_on' => $dates ? max($dates) : null,
                    'drs_complete' => $complete, 'drs_checked_at' => $now,
                ]);
                $c['drs'] += count($list);
                $c['delivered'] += $dates ? 1 : 0;
                $c['complete'] += $complete ? 1 : 0;
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('order_drs')->upsert($chunk, ['shopify_order_name', 'dr_no'], ['received_on', 'delivered_value', 'fetched_at']);
            }
            // asked, and the API has no DR for them yet
            DB::table('orders')->whereIn('name', array_diff($asked, array_keys($drs)))->update(['drs_checked_at' => $now]);
        } catch (Throwable $e) {
            // only the class: a message can carry a host
            $run->update(['status' => 'failed', 'finished_at' => now(), 'counts' => $c, 'error' => $e instanceof RuntimeException ? $e->getMessage() : class_basename($e)]);

            return;
        }

        $run->update(['status' => 'done', 'finished_at' => now(), 'counts' => $c]);
    }

    /**
     * One call to the remittance API for a batch of CRS numbers. Throws on a failed call (after logging it).
     *
     * @param  list<string>  $names
     * @return list<array<string, mixed>>
     */
    public static function ask(array $names): array
    {
        $filter = count($names) === 1 ? "po_no eq '".self::quote($names[0])."'"
            : 'po_no in ('.implode(',', array_map(fn ($n) => "'".self::quote($n)."'", $names)).')';
        $t = hrtime(true);
        $log = ['orders' => count($names), 'first' => array_slice($names, 0, 5)];
        try {
            $r = Http::withHeaders(['Ocp-Apim-Subscription-Key' => config('services.azure_ra.key'), 'Cache-Control' => 'no-cache'])
                ->acceptJson()->timeout(60)->get(config('services.azure_ra.url'), ['$filter' => $filter]);
        } catch (ConnectionException $e) {
            ApiLog::record('erp', 'Find order DRs', 'GET remittance advice', null, ApiLog::ms($t), false, $log, ['error' => 'Could not reach the API.']);

            throw $e;
        }
        $rows = $r->ok() ? $r->json() : null;
        ApiLog::record('erp', 'Find order DRs', 'GET remittance advice', $r->status(), ApiLog::ms($t), is_array($rows), $log,
            ['http' => $r->status(), 'rows' => is_array($rows) ? count($rows) : null]);

        return is_array($rows) ? $rows : throw new RuntimeException("The remittance API answered HTTP {$r->status()}.");
    }

    /** An OData string literal: a quote is doubled. */
    private static function quote(string $s): string
    {
        return str_replace("'", "''", $s);
    }

    /** Is Report a problem still open on this order? (docs/rules.md, Orders: from the latest delivery, or while we still look for one) */
    public static function reportOpen(?string $lastDelivered, Carbon $fulfilled, ?Carbon $since): bool
    {
        if ($since === null) {
            return true; // the window is off
        }
        if ($lastDelivered !== null) {
            return $lastDelivered >= $since->toDateString();
        }

        // no delivery date yet: open while the job still looks for one, then counted from the shipping
        return $fulfilled->gte(now()->subDays(self::STOP_DAYS)) || $fulfilled->gte($since);
    }
}
