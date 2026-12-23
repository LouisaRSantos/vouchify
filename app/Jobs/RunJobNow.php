<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Settings, Run now (slice 20b-2, docs/rules.md, Roles): runs one scheduled job once, from the queue, when an admin presses the button. Only jobs
 * that read and are safe to run twice are listed (no voucher creation, no emails). The wrapped job writes its own `sync_runs` row, so the
 * Settings page reads the result there. A job that finds nothing to do writes none. Put on the queue by `POST /api/settings/jobs/{key}/run`.
 */
class RunJobNow implements ShouldQueue
{
    use Dispatchable, Queueable;

    /** key (as in SettingsController::JOBS) => the job class whose `handle` runs */
    public const JOBS = [
        'usage' => SyncVoucherUsage::class,
        'customers' => RefreshShopifyCustomers::class,
        'items' => SyncItems::class,
        'sheet' => SyncSheetRequests::class,
        'orders' => SyncShopifyOrders::class,
        'drs' => SyncOrderDrs::class,
    ];

    /** One try: the page shows the failed run and the person can press the button again. */
    public int $tries = 1;

    public function __construct(public string $key) {}

    public function handle(): void
    {
        // a person asked: the order sync and the delivery check skip their waits (never their off switch)
        $job = in_array($this->key, ['orders', 'drs'], true) ? new (self::JOBS[$this->key])(force: true) : new (self::JOBS[$this->key]);
        app()->call([$job, 'handle']);
    }
}
