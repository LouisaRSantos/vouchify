<?php

namespace App\Jobs;

use App\Models\RequestEvent;
use App\Models\Setting;
use App\Models\SyncRun;
use App\Support\GoogleSheet;
use App\Support\SheetImporter;
use App\Support\SheetWriter;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Keeps Vouchify in step with the old Google Sheet while the old form still runs (docs/rules.md, Old data import).
 * Scheduler, every 5 minutes, inline. Does nothing (1 query, no Google call) until the setting `sheet_sync_on` is on.
 * Reads the sheet and runs SheetImporter: only rows that changed are written, and a run that changed nothing writes
 * no sync_runs row. A Google failure is one failed sync_runs row; the next run retries. No Shopify call, no email.
 * With `sheet_two_way_on` too, a form request for a delivery that is already taken is returned as a duplicate, and what
 * Vouchify did is then written back (SheetWriter, docs/pilot.md), after the copy has seen the sheet's own changes.
 */
class SyncSheetRequests
{
    public function handle(GoogleSheet $sheet, SheetImporter $importer, SheetWriter $writer): void
    {
        $on = Setting::whereIn('key', ['sheet_sync_on', 'sheet_two_way_on'])->pluck('value', 'key');
        if (! ($on['sheet_sync_on'] ?? Setting::DEFAULTS['sheet_sync_on'])) {
            return;
        }

        try {
            $rows = $sheet->rows();
        } catch (RuntimeException $e) {
            SyncRun::create(['type' => 'sheet_import', 'status' => 'failed', 'started_at' => now(), 'finished_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 400)]);

            return;
        }

        try {
            $importer->import($rows);
        } catch (Throwable) {
            return; // the importer already wrote the failed sync_runs row
        }

        if (! ($on['sheet_two_way_on'] ?? Setting::DEFAULTS['sheet_two_way_on'])) {
            return;
        }
        $this->returnDuplicates();
        $started = now();
        try {
            $counts = $writer->write($sheet);
        } catch (RuntimeException $e) {
            SyncRun::create(['type' => 'sheet_write', 'status' => 'failed', 'started_at' => $started, 'finished_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 400)]);

            return;
        }
        if ($counts['written'] > 0) {
            SyncRun::create(['type' => 'sheet_write', 'status' => 'done', 'started_at' => $started, 'finished_at' => now(), 'counts' => $counts]);
        }
    }

    /**
     * A Google Form request still To verify whose delivery already has a voucher, or has a claim filed in Vouchify that holds
     * it or is the same customer's: returned to the customer (docs/pilot.md). Any other match is only flagged, on the screen.
     */
    private function returnDuplicates(): void
    {
        $ids = DB::table('voucher_requests as r')
            ->where('r.source', 'import')->where('r.stage', 'filed')->whereNull('r.deleted_at')
            ->where(fn ($q) => $q
                ->whereExists(fn ($v) => $v->from('vouchers as v')->whereColumn('v.request_id', '!=', 'r.id')
                    ->where(fn ($v) => $v->whereColumn('v.code', 'r.sheet_code')->orWhere(fn ($v) => $v->where('r.dr_no', '!=', '')->whereColumn('v.dr_no', 'r.dr_no'))))
                ->orWhereExists(fn ($x) => $x->from('voucher_requests as x')->where('x.source', 'customer')->whereNull('x.deleted_at')
                    ->where(fn ($x) => $x->whereColumn('x.customer_dr', 'r.sheet_code')
                        ->orWhere(fn ($x) => $x->whereColumn('x.customer_id', 'r.customer_id')->whereColumn('x.dr_key', 'r.sheet_code')))))
            ->limit(50) // a run; the rest follow in five minutes
            ->pluck('r.id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id) {
                $done = DB::table('voucher_requests')->where('id', $id)->where('stage', 'filed')
                    ->update(['stage' => 'returned', 'remarks' => SheetWriter::DUPLICATE, 'sheet_state' => 'due', 'updated_at' => now()]);
                if ($done) {
                    RequestEvent::record($id, 'returned', 'system', null, 'filed', 'returned', SheetWriter::DUPLICATE);
                }
            });
        }
    }
}
