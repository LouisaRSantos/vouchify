<?php

namespace App\Jobs;

use App\Models\SyncRun;
use App\Support\ApiLog;
use App\Support\Shopify;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Settings, Test (slice 20b, docs/rules.md, Roles): one harmless read to see that a connection works. `shopify` asks for the shop's
 * name and the app's scopes (kept in the run's `counts`), `erp` runs `select 1` on the BOS connection, `bos_api` asks the remittance API for one order number that does not exist (slice 34c). Writes nothing but one `sync_runs` row (`test_shopify`, `test_erp`, `test_bos_api`); the
 * Settings page reads it. Put on the queue by `POST /api/settings/connections/{name}/test`, never run inside a page request.
 */
class TestConnection implements ShouldQueue
{
    use Dispatchable, Queueable;

    public const NAMES = ['shopify', 'erp', 'bos_api'];

    /** One try: a failure is the result the person asked for. */
    public int $tries = 1;

    public function __construct(public string $name) {}

    public function handle(Shopify $shopify): void
    {
        $run = SyncRun::create(['type' => 'test_'.$this->name, 'status' => 'running', 'started_at' => now()]);

        try {
            // Shopify's answer also names the scopes the app holds (Settings shows whether it may read every order)
            $counts = null;
            if ($this->name === 'shopify') {
                $counts = ['scopes' => $shopify->shopInfo()['scopes']];
            } elseif ($this->name === 'bos_api') {
                SyncOrderDrs::ask(['CRS0']);
            } else {
                ApiLog::run('erp', 'Test connection', 'SELECT 1', null, fn () => DB::connection('erp')->select('select 1'));
            }
            $run->update(['status' => 'done', 'finished_at' => now(), 'counts' => $counts]);
        } catch (Throwable $e) {
            // the message stays on the server (it can name a host); the page only shows Failed
            $run->update(['status' => 'failed', 'finished_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 400)]);
        }
    }
}
