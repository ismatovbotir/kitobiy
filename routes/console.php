<?php

use App\Mcp\Tools\ServerHealthTool;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Weekly Wikidata import of shared catalog data. Needs a cPanel cron entry:
 * * * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
 */
Schedule::command('catalog:import-publishers')->weeklyOn(1, '03:00')->withoutOverlapping();
Schedule::command('catalog:import-authors')->weeklyOn(1, '03:30')->withoutOverlapping();
// Books sent in by photos are read within a minute (cPanel: cron, no queue worker).
Schedule::command('kitobiy:read-intakes')->everyMinute()->withoutOverlapping(10);
// A test-set reading started on the admin page "Test" (can take many minutes).
Schedule::command('kitobiy:run-test-set')->everyMinute()->withoutOverlapping(120);
Schedule::command('kitobiy:send-loan-reminders')->dailyAt('09:00')->timezone('Asia/Tashkent')->withoutOverlapping();

// Heartbeat: shows in the server health report whether the cron entry runs.
Schedule::call(fn () => Cache::forever(ServerHealthTool::HEARTBEAT_KEY, now()->toIso8601String()))
    ->everyMinute()
    ->name('scheduler-heartbeat');
