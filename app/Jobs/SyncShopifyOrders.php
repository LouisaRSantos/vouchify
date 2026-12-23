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
 * `orders_sync_minutes` have passed since the last run started (`force` skips that wait). Reads orders changed since the watermark (setting
 * `shopify_orders_since`; the first run gets every order Shopify lets the app see, about 60 days), PAGES pages of 50 at most a run,
 * and saves each page in one upsert keyed by the Shopify order ID. Cancelled orders are kept with `cancelled_at`. Nothing is deleted.
 * The watermark moves after each saved page, so a failed or capped run resumes there.
 * ponytail: if more than PAGES x 50 orders share one updatedAt (a bulk edit) the watermark cannot pass them.
 */
class SyncShopifyOrders
{
    public const PAGES = 20;

    /** @param bool $force skip the wait between runs (a run by hand); the off switch still holds */
    public function __construct(public bool $force = false) {}

    public function handle(Shopify $shopify): void
    {
        $set = Setting::whereIn('key', ['orders_sync_on', 'orders_sync_minutes', 'shopify_orders_since'])->pluck('value', 'key');
        if (! ($set['orders_sync_on'] ?? Setting::DEFAULTS['orders_sync_on'])) {
            return;
        }
        $last = SyncRun::where('type', 'shopify_orders')->max('started_at');
        $minutes = (int) ($set['orders_sync_minutes'] ?? Setting::DEFAULTS['orders_sync_minutes']);
        // a minute of slack: the scheduler wakes on the quarter hour, so "60" must not slip to 75 because the last run started a few seconds late
        if (! $this->force && $last && now()->subMinutes($minutes - 1)->lt($last)) {
            return;
        }

        $since = $set['shopify_orders_since'] ?? null;
        $run = SyncRun::create(['type' => 'shopify_orders', 'status' => 'running', 'started_at' => now()]);
        $c = ['seen' => 0, 'pages' => 0];
        $cursor = null;

        try {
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
