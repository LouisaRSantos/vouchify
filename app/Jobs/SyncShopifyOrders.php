<?php

namespace App\Jobs;

use App\Models\Setting;
use App\Models\SyncRun;
use App\Support\Shopify;
use App\Support\ShopifyException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Keeps a copy of the Shopify orders for the customer's Orders page (slice 34, docs/rules.md, Orders). Scheduler, every 15 minutes,
 * inline. Only reads Shopify, safe to run twice. Does nothing (no Shopify call, no run row) while `orders_sync_on` is off, or until
 * `orders_sync_minutes` have passed since the last run started (`force` skips that wait; 15 minutes at most while the history fill
 * is unfinished). Two passes share PAGES pages of 50 a run, each page saved in one upsert keyed by the Shopify order ID:
 * 1. changes: orders changed since the watermark (setting `shopify_orders_since`; a first run starts 60 days back);
 * 2. the history fill (slice 34h): older orders, newest first, back to `orders_history_months` (or every order with
 *    `orders_history_all`). Its place is the setting `shopify_orders_backfill` {want, before, done}: a new want starts it again from now,
 *    `done` once Shopify has no more (also when it gives nothing past 60 days without `read_all_orders`).
 * Cancelled orders are kept with `cancelled_at`. Nothing is deleted. Both places move after each saved page, so a failed or capped run resumes.
 * ponytail: if more than PAGES x 50 orders share one updatedAt (a bulk edit) the watermark cannot pass them.
 */
class SyncShopifyOrders
{
    public const PAGES = 20;

    /** The wait between runs while the history fill is unfinished: the scheduler's own beat. */
    public const CATCH_UP_MINUTES = 15;

    /** @param bool $force skip the wait between runs (a run by hand); the off switch still holds */
    public function __construct(public bool $force = false) {}

    public function handle(Shopify $shopify): void
    {
        $keys = ['orders_sync_on', 'orders_sync_minutes', 'orders_history_months', 'orders_history_all', 'shopify_orders_since', 'shopify_orders_backfill'];
        $set = [...Setting::DEFAULTS, ...Setting::whereIn('key', $keys)->pluck('value', 'key')->all()];
        if (! $set['orders_sync_on']) {
            return;
        }
        $want = $set['orders_history_all'] ? 'all' : (string) $set['orders_history_months'];
        $fill = $set['shopify_orders_backfill'] ?? null;
        if (($fill['want'] ?? null) !== $want) {
            $fill = ['want' => $want, 'before' => null, 'done' => false]; // a new reach starts again from now
        }
        $last = SyncRun::where('type', 'shopify_orders')->max('started_at');
        $minutes = $fill['done'] ? (int) $set['orders_sync_minutes'] : min((int) $set['orders_sync_minutes'], self::CATCH_UP_MINUTES);
        // a minute of slack: the scheduler wakes on the quarter hour, so "60" must not slip to 75 because the last run started a few seconds late
        if (! $this->force && $last && now()->subMinutes($minutes - 1)->lt($last)) {
            return;
        }

        $since = $set['shopify_orders_since'] ?? now()->subDays(60)->utc()->toIso8601ZuluString();
        $run = SyncRun::create(['type' => 'shopify_orders', 'status' => 'running', 'started_at' => now()]);
        $c = ['seen' => 0, 'older' => 0, 'pages' => 0];

        try {
            $cursor = null;
            do {
                $page = $shopify->ordersPage($cursor, $since);
                $cursor = $page['next'];
                $c['pages']++;

                if ($page['nodes']) {
                    $this->save($page['nodes']);
                    $c['seen'] += count($page['nodes']);
                    Setting::updateOrCreate(['key' => 'shopify_orders_since'], ['value' => end($page['nodes'])['updatedAt']]);
                }
            } while ($cursor && $c['pages'] < self::PAGES);

            // the history fill, with the pages left; `before` is inclusive, so a run that resumes saves its first order again (an upsert)
            $from = $want === 'all' ? null : now()->subMonthsNoOverflow((int) $want)->utc()->toIso8601ZuluString();
            $cursor = null;
            while (! $fill['done'] && $c['pages'] < self::PAGES) {
                $page = $shopify->olderOrdersPage($cursor, $fill['before'], $from);
                $cursor = $page['next'];
                $c['pages']++;
                if ($page['nodes']) {
                    $this->save($page['nodes']);
                    $c['older'] += count($page['nodes']);
                    $fill['before'] = end($page['nodes'])['createdAt'];
                }
                $fill['done'] = ! $cursor;
                Setting::updateOrCreate(['key' => 'shopify_orders_backfill'], ['value' => $fill]);
            }
        } catch (Throwable $e) {
            // ShopifyException messages are safe to store; anything else gets only its class, never connection details
            $run->update(['status' => 'failed', 'finished_at' => now(), 'counts' => $c, 'error' => $e instanceof ShopifyException ? $e->getMessage() : class_basename($e)]);

            return;
        }

        $run->update(['status' => 'done', 'finished_at' => now(), 'counts' => $c]);
    }

    /** @param list<array<string, mixed>> $nodes */
    private function save(array $nodes): void
    {
        $now = now();
        $rows = [];
        foreach ($nodes as $n) {
            $done = array_filter($n['fulfillments'] ?? [], fn ($f) => ($f['status'] ?? '') === 'SUCCESS');
            $rows[] = [
                'shopify_order_id' => preg_replace('/\D/', '', $n['id']), // digits only, kept as text
                'name' => mb_substr((string) $n['name'], 0, 20),
                'shopify_customer_id' => isset($n['customer']['id']) ? preg_replace('/\D/', '', $n['customer']['id']) : null,
                'placed_at' => $this->time($n['createdAt']),
                'financial_status' => $n['displayFinancialStatus'] ?? null,
                'fulfillment_status' => $n['displayFulfillmentStatus'] ?? null,
                'fulfilled_at' => $done ? $this->time(min(array_column($done, 'createdAt'))) : null,
                'cancelled_at' => $this->time($n['cancelledAt'] ?? null),
                'subtotal' => $this->money($n['currentSubtotalPriceSet'] ?? null),
                'discounts' => $this->money($n['currentTotalDiscountsSet'] ?? null),
                'total' => $this->money($n['currentTotalPriceSet'] ?? null),
                'items' => json_encode(array_map(fn ($l) => ['title' => $l['title'], 'sku' => $l['sku'] ?? null, 'qty' => (int) $l['quantity'],
                    'price' => $this->money($l['originalUnitPriceSet'] ?? null)], $n['lineItems']['nodes'] ?? [])),
                'shopify_updated_at' => $this->time($n['updatedAt']),
                'synced_at' => $now,
            ];
        }

        DB::table('orders')->upsert($rows, ['shopify_order_id'], array_diff(array_keys($rows[0]), ['shopify_order_id']));
    }

    /** Shopify's UTC time as Manila wall time, the way every timestamp here is stored. */
    private function time(?string $iso): ?string
    {
        return $iso ? CarbonImmutable::parse($iso)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s') : null;
    }

    /** "16470.0" -> "16470.00". A decimal string, never a float. */
    private function money(?array $set): string
    {
        return bcadd((string) ($set['shopMoney']['amount'] ?? '0'), '0', 2);
    }
}
