<?php

use App\Services\Canteen\PortalQualificationImports;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// Automatically update exam statuses based on dates and active sessions
Schedule::command('exams:update-statuses')->everyMinute()->withoutOverlapping(10);
Schedule::command('results-sms:purge-expired')->daily();

Schedule::call(fn () => app(PortalQualificationImports::class)->purgeExpired())->daily()->name('canteen-purge-upload-previews');

// Scan active examinations without competing with an unfinished scan.
Schedule::command('exams:monitor-integrity')->everyFiveMinutes()->withoutOverlapping(15);
