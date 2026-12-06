<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('pfms:monitor')->everyMinute()->withoutOverlapping(5);
Schedule::command('pfms:security-scan')->dailyAt('01:00')->timezone('Africa/Kampala')->withoutOverlapping(30);
Schedule::command('pfms:backup')->dailyAt('02:00')->timezone('Africa/Kampala')->withoutOverlapping(60);
Schedule::command('pfms:backup-verify --latest')->weeklyOn(0, '03:00')->timezone('Africa/Kampala')->withoutOverlapping(60);
Schedule::command('pfms:operations-prune')->dailyAt('04:00')->timezone('Africa/Kampala')->withoutOverlapping(30);
Schedule::command('queue:prune-failed --hours=2160')->dailyAt('04:30')->timezone('Africa/Kampala');
