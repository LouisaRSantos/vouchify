<?php

namespace App\Console\Commands;

use App\Jobs\RefreshShopifyCustomers;
use App\Models\SyncRun;
use App\Support\Shopify;
use Illuminate\Console\Command;

/** The first load of the Shopify customer list by hand: runs the nightly job until nothing is waiting (reads only). */
class RefreshCustomers extends Command
{
    protected $signature = 'vouchify:refresh-customers';

    protected $description = 'Copy the Shopify customer list into Vouchify (reads Shopify, writes only customers)';

    public function handle(Shopify $shopify, RefreshShopifyCustomers $job): int
    {
        for ($i = 0; $i < 20 && $job->handle($shopify); $i++) {
            $this->line('More waiting, running again...');
        }

        $run = SyncRun::where('type', 'shopify_customers')->latest('id')->first();
        $this->info("{$run->status}: ".json_encode($run->counts).($run->error ? " ({$run->error})" : ''));

        return $run->status === 'done' ? self::SUCCESS : self::FAILURE;
    }
}
