<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('ventas:resumenes')->dailyAt('23:30')->withoutOverlapping();
Schedule::command('ventas:pendientes')->everyTenMinutes()->withoutOverlapping();
