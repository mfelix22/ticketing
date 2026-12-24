<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule overdue ticket checks every hour (paused when Cutover Background Job Freeze is ON)
Schedule::command('tickets:check-overdue')
    ->hourly()
    ->when(fn () => !\App\Support\CutoverControl::isSyncFrozen());
