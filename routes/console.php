<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('exchange-rates:update')->dailyAt('00:10');
Schedule::command('notifications:generate')->dailyAt('08:00');
Schedule::command('ai:insights:daily')
    ->dailyAt('08:00')
    ->timezone('Asia/Phnom_Penh')
    ->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
