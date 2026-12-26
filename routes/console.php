<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('monitors:check-due')->everyMinute()->withoutOverlapping();
Schedule::command('notifications:process-pending')->everyMinute()->withoutOverlapping();
Schedule::command('pulseops:prune --execute')
    ->dailyAt('03:15')
    ->timezone('UTC')
    ->when(static fn (): bool => config('retention.enabled') === true)
    ->withoutOverlapping(30);
