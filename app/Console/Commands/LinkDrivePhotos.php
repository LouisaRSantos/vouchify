<?php

namespace App\Console\Commands;

use App\Support\SheetImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Slice 12c-1, run once after deploy: links the photos of requests imported before 12c to their Google Drive files, from the
 * `images` kept in each `imported` event. No Google call. Re-runnable: a request that already has a Drive photo is skipped.
 */
class LinkDrivePhotos extends Command
{
    protected $signature = 'vouchify:link-drive-photos';

    protected $description = 'Link the imported requests to their old form photos in Google Drive (no Google call, re-runnable)';

    public function handle(): int
    {
        $done = array_flip(DB::table('request_photos')->where('source', 'drive')->distinct()->pluck('request_id')->all());
        $linked = $requests = 0;

        DB::table('request_events')->where('action', 'imported')->select('id', 'request_id', 'meta')->lazyById(500)
            ->reject(fn ($e) => isset($done[$e->request_id]))
            ->map(fn ($e) => SheetImporter::driveRows($e->request_id, (string) (json_decode($e->meta ?? '', true)['sheet']['images'] ?? '')))
            ->filter()
            ->chunk(500)
            ->each(function ($chunk) use (&$linked, &$requests) {
                $rows = $chunk->flatten(1)->all();
                DB::table('request_photos')->insert($rows);
                $linked += count($rows);
                $requests += $chunk->count();
            });

        $this->info("Linked {$linked} Drive photos to {$requests} requests.");

        return self::SUCCESS;
    }
}
