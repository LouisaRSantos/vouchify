<?php

namespace App\Jobs;

use App\Models\RequestEvent;
use App\Models\SyncRun;
use App\Support\Shopify;
use App\Support\ShopifyException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Finds out which active codes were used (docs/rules.md, Vouchers; docs/shopify.md, Used or not). Runs from the
 * scheduler every hour, inline, and is safe to run twice. Only reads Shopify. It goes through every active voucher, the one
 * checked longest ago first, and asks Shopify for their usage CHUNK codes at a time, PAUSE seconds apart (Shopify gives back
 * 100 points a second). It starts no new call after $seconds: the rest go first in the next run (QA-16). For each code with
 * asyncUsageCount of 1 or more:
 *  - marks the voucher used, with the time and the order's name when Shopify has the order yet;
 *  - moves its request from issued to used and writes a code_used event (the update also moves the live-update stamp).
 * A code Shopify no longer knows stays active with the error saved. A Shopify failure changes nothing: next hour retries.
 * Queries: 1 to find the work (none = no Shopify call, no sync_runs row), one checked_at update per call, and about
 * 3 writes per newly used code. The orders of used codes are read ORDERS at a time.
 * ponytail: every active voucher is loaded at once (5 short columns); read them page by page if there are ever over 50,000.
 */
class SyncVoucherUsage
{
    public const CHUNK = 100;

    public const ORDERS = 25;

    public const PAUSE = 2;

    public const SECONDS = 300;

    public function __construct(private int $seconds = self::SECONDS) {}

    public function handle(Shopify $shopify): void
    {
        $vouchers = DB::table('vouchers')
            ->where('status', 'active')
            ->whereNotNull('shopify_discount_id')
            ->orderBy('checked_at') // never-checked (null) first on MySQL and SQLite
            ->orderBy('id')
            ->get(['id', 'request_id', 'code', 'amount', 'shopify_discount_id'])
            // one malformed id (an old sheet row) makes Shopify reject the whole batch of 100, so it is left out
            ->filter(fn ($v) => preg_match('~^gid://shopify/DiscountCodeNode/\d+$~', $v->shopify_discount_id));

        if ($vouchers->isEmpty()) {
            return;
        }

        $run = SyncRun::create(['type' => 'shopify_usage', 'status' => 'running', 'started_at' => now()]);
        $counts = ['checked' => 0, 'used' => 0, 'missing' => 0];
        $started = hrtime(true);

        try {
            foreach ($vouchers->chunk(self::CHUNK)->values() as $i => $chunk) {
                if ($i > 0) {
                    if ((hrtime(true) - $started) / 1e9 >= $this->seconds) {
                        break;
                    }
                    Sleep::for(self::PAUSE)->seconds();
                }
                $usage = $shopify->usageByIds($chunk->pluck('shopify_discount_id')->all());
                $quiet = $used = [];

                foreach ($chunk as $v) {
                    $counts['checked']++;
                    if (! array_key_exists($v->shopify_discount_id, $usage)) {
                        $counts['missing']++;
                        DB::table('vouchers')->where('id', $v->id)->update(['checked_at' => now(), 'error' => 'The code was not found in Shopify.', 'updated_at' => now()]);
                    } elseif ($usage[$v->shopify_discount_id] >= 1) {
                        $used[] = $v;
                    } else {
                        $quiet[] = $v->id;
                    }
                }

                if ($quiet) {
                    DB::table('vouchers')->whereIn('id', $quiet)->update(['checked_at' => now(), 'error' => null]);
                }
                foreach (array_chunk($used, self::ORDERS) as $some) {
                    try {
                        $orders = $shopify->orderNamesByCodes(array_column($some, 'code'));
                    } catch (Throwable) {
                        $orders = []; // a failed lookup must not hold back the used mark
                    }
                    foreach ($some as $v) {
                        $this->used($v, $orders[$v->code] ?? null);
                        $counts['used']++;
                    }
                }
            }
        } catch (Throwable $e) {
            // ShopifyException messages are safe to store; anything else gets only its class, never connection details
            $error = $e instanceof ShopifyException ? $e->getMessage() : class_basename($e);
            $run->update(['status' => 'failed', 'finished_at' => now(), 'counts' => $counts, 'error' => $error]);

            return;
        }

        $run->update(['status' => 'done', 'finished_at' => now(), 'counts' => $counts]);
    }

    private function used(object $v, ?string $order): void
    {
        DB::transaction(function () use ($v, $order) {
            $marked = DB::table('vouchers')->where('id', $v->id)->where('status', 'active')->update([
                'status' => 'used', 'used_at' => now(), 'used_order_name' => $order, 'checked_at' => now(), 'error' => null, 'updated_at' => now(),
            ]);
            if (! $marked) {
                return; // a run at the same moment (Run now) was first
            }

            $moved = DB::table('voucher_requests')->where('id', $v->request_id)->where('stage', 'issued')
                ->update(['stage' => 'used', 'updated_at' => now()]);

            if ($moved) {
                RequestEvent::record($v->request_id, 'code_used', 'system', null, 'issued', 'used',
                    $order ? "The code {$v->code} was used on order {$order}." : "The code {$v->code} was used.",
                    ['code' => $v->code, 'amount' => bcadd((string) $v->amount, '0', 2), 'order' => $order]);
            }
        });
    }
}
