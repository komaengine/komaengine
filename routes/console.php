<?php

use App\Engine\Health\Heartbeats;
use App\Engine\Updates\AutoPatchUpdates;
use App\Engine\Updates\CliFacts;
use App\Engine\Updates\UpdateCheck;
use App\Engine\Updates\UpdateRetention;
use Illuminate\Console\Application;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// A requested core update, one phase per minute, each in its own process.
// First, so other tasks do not delay it, and also in maintenance mode, which
// the update itself turns on. With nothing requested it checks for one file.
Schedule::command('koma:update:run')
    ->everyMinute()
    ->evenInMaintenanceMode();

Schedule::command('koma:publish-scheduled')
    ->everyMinute()
    ->withoutOverlapping(5);

// The optional update notice: does nothing until an administrator turns it
// on, then fetches the release feed at most once a day.
Schedule::call(fn (UpdateCheck $updates) => $updates->runIfDue())
    ->hourly()
    ->name('koma:update-check');

// Automatic patch updates, when an administrator turned them on: at 03:00
// in the site's time zone, a newer patch release the daily check verified
// is requested, once per version. Off by default; never minor or major.
Schedule::call(fn (AutoPatchUpdates $automatic) => $automatic->run())
    ->dailyAt(AutoPatchUpdates::AT)
    ->timezone((string) config('app.timezone'))
    ->name('koma:auto-patch-update');

// What one-click updates keep for rolling back (previous and failed
// versions, database copies) is deleted after 14 days, or once a later
// update succeeds if that is later; never while an update is under way.
Schedule::call(fn (UpdateRetention $retention) => $retention->prune())
    ->daily()
    ->name('koma:update-retention');

// Facts about cron's PHP for the Updates page's checklist, including a hash
// of every package file. Checked every minute so the first facts arrive soon
// after install, recorded at most every 15 minutes.
Schedule::call(fn (CliFacts $facts) => $facts->recordIfDue())
    ->everyMinute()
    ->name('koma:update-cli-facts');

// Record when schedule:run last ran, for the health page.
Schedule::call(fn (Heartbeats $heartbeats) => $heartbeats->recordSchedulerRun())
    ->everyMinute()
    ->name('koma:scheduler-heartbeat');

// With KOMA_QUEUE_VIA_SCHEDULER, one cron job is enough on a hosting panel:
// schedule:run also starts a background worker that drains both queues and
// exits. The lock outlives the longest import (3,600 seconds), so a running
// import never gets a second worker; schedule:finish releases it when the
// worker exits. The memory limit is set here because a panel's PHP settings
// apply to the website, not to cron jobs.
if (config('koma.queue.via_scheduler')) {
    Schedule::exec(Application::phpBinary().' -d memory_limit=512M '.Application::artisanBinary()
        .' queue:work database --queue=archive-imports,default --tries=1 --timeout=3600 --sleep=3 --stop-when-empty')
        ->everyMinute()
        ->withoutOverlapping(70)
        ->runInBackground();
}
