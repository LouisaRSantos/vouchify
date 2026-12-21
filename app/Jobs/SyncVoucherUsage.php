<?php

namespace App\Jobs;

use App\Models\RequestEvent;
use App\Models\SyncRun;
use App\Support\Shopify;
use App\Support\ShopifyException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Finds out which active codes were used (docs/rules.md, Vouchers; docs/shopify.md, Used or not). Runs from the
 * scheduler every hour, inline, and is safe to run twice. Only reads Shopify. It takes the active vouchers that were
 * checked longest ago, asks Shopify for their usage CHUNK codes at a time (at most CHUNKS calls a run, so a long list is
 * covered over several runs), and for each code with asyncUsageCount of 1 or more:
 *  - marks the voucher used, with the time and the order's name when Shopify has the order yet;
 *  - moves its request from issued to used and writes a code_used event (the update also moves the live-update stamp).
 * A code Shopify no longer knows stays active with the error saved. A Shopify failure changes nothing: next hour retries.
 * Queries: 1 to find the work (none = no Shopify call, no sync_runs row), one checked_at update per call, and about
 * 3 writes per newly used code.
 */
class SyncVoucherUsage
{
    public const CHUNK = 100;

    public const CHUNKS = 5;

    public function handle(Shopify $shopify): void
    {
        $vouchers = DB::table('vouchers')
            ->where('status', 'active')
            ->whereNotNull('shopify_discount_id')
            ->orderBy('checked_at') // never-checked (null) first on MySQL and SQLite
            ->orderBy('id')
            ->limit(self::CHUNK * self::CHUNKS)
            ->get(['id', 'request_id', 'code', 'amount', 'shopify_discount_id']);

        if ($vouchers->isEmpty()) {
            return;
        }

        $run = SyncRun::create(['type' => 'shopify_usage', 'status' => 'running', 'started_at' => now()]);
        $counts = ['checked' => 0, 'used' => 0, 'missing' => 0];

        try {
            foreach ($vouchers->chunk(self::CHUNK) as $chunk) {
                $usage = $shopify->usageByIds($chunk->pluck('shopify_discount_id')->all());
                $quiet = [];

                foreach ($chunk as $v) {
                    $counts['checked']++;
                    if (! array_key_exists($v->shopify_discount_id, $usage)) {
                        $counts['missing']++;
                        DB::table('vouchers')->where('id', $v->id)->update(['checked_at' => now(), 'error' => 'The code was not found in Shopify.', 'updated_at' => now()]);
                    } elseif ($usage[$v->shopify_discount_id] >= 1) {
                        $this->used($shopify, $v);
                        $counts['used']++;
                    } else {
                        $quiet[] = $v->id;
                    }
                }

                if ($quiet) {
                    DB::table('vouchers')->whereIn('id', $quiet)->update(['checked_at' => now(), 'error' => null]);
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

    private function used(Shopify $shopify, object $v): void
    {
        try {
            $order = $shopify->orderNameByCode($v->code); // a failed lookup must not hold back the used mark
        } catch (Throwable) {
            $order = null;
        }

        DB::transaction(function () use ($v, $order) {
            DB::table('vouchers')->where('id', $v->id)->update([
                'status' => 'used', 'used_at' => now(), 'used_order_name' => $order, 'checked_at' => now(), 'error' => null, 'updated_at' => now(),
            ]);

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
