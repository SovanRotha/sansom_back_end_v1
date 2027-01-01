<?php

use App\Models\ActivityLog;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('exchange-rates:update')->dailyAt('00:10');
// 8:00 in Cambodia, so rent and budget reminders come in the morning; it is still the same
// day in UTC then (01:00), so nothing that counts days in UTC moves to another day.
Schedule::command('notifications:generate')->dailyAt('08:00')->timezone('Asia/Phnom_Penh');
// Old security log entries; see ActivityLog::KEEP_DAYS.
Schedule::command('model:prune', ['--model' => [ActivityLog::class]])->dailyAt('02:30');
// Sign-ins made without "Remember me" end after a few hours; clear them away a day later.
Schedule::command('sanctum:prune-expired', ['--hours' => 24])->dailyAt('02:45');
// From 8:00 every hour until 20:00: whoever already has today's analysis is skipped, so it
// still comes once a day, and a person the AI could not answer for is tried again.
Schedule::command('ai:insights:daily')
    ->hourly()
    ->between('8:00', '20:00')
    ->timezone('Asia/Phnom_Penh')
    ->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
