<?php

namespace App\Console\Commands;

use App\Jobs\SyncItems;
use App\Models\SyncRun;
use Illuminate\Console\Command;

/** The first load of the item list by hand: runs the nightly job once (reads BOS, writes only `items`). */
class SyncItemsCommand extends Command
{
    protected $signature = 'vouchify:sync-items';

    protected $description = 'Copy the BOS item master into Vouchify (reads BOS, writes only items)';

    public function handle(SyncItems $job): int
    {
        $job->handle();

        $run = SyncRun::where('type', 'items')->latest('id')->first();
        $this->info("{$run->status}: ".json_encode($run->counts).($run->error ? " ({$run->error})" : ''));

        return $run->status === 'done' ? self::SUCCESS : self::FAILURE;
    }
}
