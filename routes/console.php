<?php

use App\Jobs\CheckDrInErp;
use App\Jobs\CoverRaRequests;
use App\Jobs\CreateShopifyVoucher;
use App\Jobs\RefreshShopifyCustomers;
use App\Jobs\SendInvites;
use App\Jobs\SendRequestEmails;
use App\Jobs\SyncItems;
use App\Jobs\SyncOrderDrs;
use App\Jobs\SyncSheetRequests;
use App\Jobs\SyncShopifyOrders;
use App\Jobs\SyncVoucherUsage;
use App\Support\CacheWarmer;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// A page never fills a cache (docs/optimization.md, Caches). Run after a deploy and after cache:clear; the scheduler also runs it every minute.
Artisan::command('vouchify:warm-cache', function () {
    $filled = CacheWarmer::run();
    $this->info($filled ? 'Filled: '.implode(', ', $filled).'.' : 'Every cache was already warm.');
})->purpose('Fill the caches that page requests read');

// BOS check (docs/rules.md, BOS): runs inline from the cron's schedule:run, no queue worker needed.
Schedule::job(new CheckDrInErp)->name('check-dr-in-erp')->everyMinute()->withoutOverlapping(10);

// Shopify codes (docs/shopify.md): makes the code of every approved request, at most 10 a run, retries failures.
Schedule::job(new CreateShopifyVoucher)->name('create-shopify-voucher')->everyMinute()->withoutOverlapping(10);

// Customer emails (docs/rules.md, Customer emails): received, returned, rejected, voucher. At most 10 a run, retries failures.
Schedule::job(new SendRequestEmails)->name('send-request-emails')->everyMinute()->withoutOverlapping(10);

// Staff invites and password-reset links (docs/rules.md, Users): mails the link for people an admin invited, inline like the line above.
Schedule::job(new SendInvites)->name('send-invites')->everyMinute()->withoutOverlapping(10);

// Usage sync (docs/shopify.md, Used or not): reads which active codes were used, all of them every hour. Only reads Shopify; 5 minutes a run at most.
Schedule::job(new SyncVoucherUsage)->name('sync-voucher-usage')->hourly()->withoutOverlapping(10);

// Customer list (docs/rules.md, Customers): copies new and changed Shopify customers. Only reads Shopify.
Schedule::job(new RefreshShopifyCustomers)->name('refresh-shopify-customers')->dailyAt('02:00')->withoutOverlapping(10);

// Item master (docs/rules.md, Items): copies the BOS items into `items`. Only reads BOS. A queued job: the cron's queue:work runs it.
Schedule::job(new SyncItems)->name('sync-items')->dailyAt('02:30')->withoutOverlapping(10);

// Old Google Sheet (docs/rules.md, Old data import): copies new and changed rows of the old form. Does nothing while `sheet_sync_on` is off.
Schedule::job(new SyncSheetRequests)->name('sync-sheet-requests')->everyFifteenMinutes()->withoutOverlapping(10);

// Shopify orders (docs/rules.md, Orders): copies new and changed orders for the customer's Orders page. Only reads Shopify. Wakes every
// 15 minutes; the job itself waits `orders_sync_minutes` between runs and does nothing while `orders_sync_on` is off.
Schedule::job(new SyncShopifyOrders)->name('sync-shopify-orders')->everyFifteenMinutes()->withoutOverlapping(10);

// Order deliveries (slice 34c, docs/rules.md, Orders): the DRs behind each shipped order and their BOS received dates. Only reads. The job
// picks what is due (3 days after shipping, every 6 hours, until complete or 60 days) and does nothing while `drs_sync_on` is off.
Schedule::job(new SyncOrderDrs)->name('sync-order-drs')->hourly()->withoutOverlapping(30);

// One delivery, one voucher (docs/rules.md, Covered): closes an RA request or a claim that the other one covers.
Schedule::job(new CoverRaRequests)->name('cover-ra-requests')->everyMinute()->withoutOverlapping(10);

// Caches (docs/optimization.md): fills any cache a deploy, a cache clear or a migration emptied. 0 queries when all is warm.
Schedule::call(fn () => CacheWarmer::run())->name('warm-cache')->everyMinute();
