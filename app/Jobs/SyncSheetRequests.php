<?php

namespace App\Jobs;

use App\Models\Setting;
use App\Models\SyncRun;
use App\Support\GoogleSheet;
use App\Support\SheetImporter;
use RuntimeException;
use Throwable;

/**
 * Keeps Vouchify in step with the old Google Sheet while the old form still runs (docs/rules.md, Old data import).
 * Scheduler, every 15 minutes, inline. Does nothing (1 query, no Google call) until the setting `sheet_sync_on` is on.
 * Reads the sheet and runs SheetImporter: only rows that changed are written, and a run that changed nothing writes
 * no sync_runs row. A Google failure is one failed sync_runs row; the next run retries. No Shopify call, no email.
 */
class SyncSheetRequests
{
    public function handle(GoogleSheet $sheet, SheetImporter $importer): void
    {
        if (! (Setting::find('sheet_sync_on')?->value ?? Setting::DEFAULTS['sheet_sync_on'])) {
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
            // the importer already wrote the failed sync_runs row
        }
    }
}
