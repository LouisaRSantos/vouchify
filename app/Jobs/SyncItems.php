<?php

namespace App\Jobs;

use App\Models\Item;
use App\Models\SyncRun;
use App\Support\ApiLog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Copies the BOS item master into `items` (docs/rules.md, Items). Runs on the queue (the cron's `queue:work`), put there by the
 * scheduler every night and by the Items page's Sync button (`POST /api/items/sync`). Only reads
 * BOS (connection `bvap`, view `vw_items_dbase`) and is safe to run twice. One read, then upserts of 200 on the BOS item
 * code. An item that left the view stays. Writes one `sync_runs` row (type `items`).
 * ponytail: rewrites every row each night (about 700 rows, 4 upserts); compare first if the view grows past a few thousand.
 */
class SyncItems implements ShouldQueue
{
    use Dispatchable, Queueable;

    /** One try: a failure is a `sync_runs` row and the page says so; the next night or click runs it again. */
    public int $tries = 1;

    public function handle(): void
    {
        $run = SyncRun::create(['type' => 'items', 'status' => 'running', 'started_at' => now()]);

        try {
            $rows = ApiLog::run('erp', 'Sync items', 'SELECT vw_items_dbase', null, fn () => DB::connection('bvap')->table('vw_items_dbase')
                ->select(['i_bositemcode', 'i_ebtitemdesc', 'i_class', 'i_uom', 'i_pcsperuom'])
                ->get(), fn ($rows) => ['rows' => $rows->count()]);

            $before = Item::count();
            $now = now();
            $items = [];
            foreach ($rows as $r) {
                $code = trim((string) $r->i_bositemcode);
                if ($code === '') {
                    continue;
                }
                $type = trim(str_replace('_', ' ', preg_replace('/^TE_/', '', (string) $r->i_class)));
                $items[$code] = [
                    'code' => mb_substr($code, 0, 30),
                    'name' => mb_substr(trim((string) $r->i_ebtitemdesc) ?: $code, 0, 255),
                    'type' => $type === '' ? null : mb_substr(ucwords(mb_strtolower($type)), 0, 40),
                    'unit' => trim((string) $r->i_uom) === '' ? null : mb_substr(trim((string) $r->i_uom), 0, 20),
                    'pcs_per_unit' => $r->i_pcsperuom,
                    'synced_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk(array_values($items), 200) as $chunk) {
                Item::upsert($chunk, ['code'], ['name', 'type', 'unit', 'pcs_per_unit', 'synced_at', 'updated_at']);
            }

            $run->update(['status' => 'done', 'finished_at' => now(),
                'counts' => ['seen' => count($items), 'added' => Item::count() - $before]]);
        } catch (Throwable $e) {
            // only the class: a connection error message can carry host and user names
            $run->update(['status' => 'failed', 'finished_at' => now(), 'error' => class_basename($e)]);
        }
    }
}
