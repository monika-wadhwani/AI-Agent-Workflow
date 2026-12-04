<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
Schedule::command('agents:expire-approvals')->everyMinute()->withoutOverlapping();
Schedule::command('agents:recover-stuck-runs')->everyMinute()->withoutOverlapping();
