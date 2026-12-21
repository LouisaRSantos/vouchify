<?php

use App\Jobs\CheckDrInErp;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// BOS check (docs/rules.md, BOS): runs inline from the cron's schedule:run, no queue worker needed.
Schedule::job(new CheckDrInErp)->name('check-dr-in-erp')->everyMinute()->withoutOverlapping(10);
