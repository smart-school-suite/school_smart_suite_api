<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Schedule::command('semesters:update-statuses')
    ->daily()
    ->at('00:00')
    ->timezone('Africa/Douala')
    ->withoutOverlapping(3600)
    ->runInBackground()
    ->onOneServer();

Schedule::command('admin:activation-code-expire-reminder-notification')
    ->dailyAt('09:00')
    ->timezone('Africa/Douala')
    ->withoutOverlapping(3600)
    ->runInBackground()
    ->onOneServer();

Schedule::command('teacher:subscription-renewal-reminder-notification')
    ->dailyAt('10:00')
    ->timezone('Africa/Douala')
    ->withoutOverlapping(3600)
    ->runInBackground()
    ->onOneServer();

Schedule::command('student:subscription-renewal-reminder-notification')
    ->dailyAt('11:00')
    ->timezone('Africa/Douala')
    ->withoutOverlapping(3600)
    ->runInBackground()
    ->onOneServer();

Schedule::command('admin:activation-code-renewal-reminder-notification')
    ->dailyAt('12:00')
    ->timezone('Africa/Douala')
    ->withoutOverlapping(3600)
    ->runInBackground()
    ->onOneServer();

Schedule::command('create-system-academic-year-command')
    ->monthlyOn(1, '00:00')
    ->timezone('Africa/Douala')
    ->withoutOverlapping(3600)
    ->runInBackground()
    ->onOneServer();


Schedule::command('students:promote')
    ->dailyAt('00:00')
    ->timezone('Africa/Douala')
    ->withoutOverlapping()
    ->runInBackground()
    ->onOneServer();

Schedule::command('exams:create-missing-candidates')
    ->dailyAt('01:00')
    ->timezone('Africa/Douala')
    ->withoutOverlapping(3600)
    ->runInBackground()
    ->onOneServer();

Schedule::command('elections:update-statuses')
    ->everyFifteenMinutes()
    ->timezone('Africa/Douala')
    ->withoutOverlapping(900)
    ->runInBackground()
    ->onOneServer();

// Imports whose worker died without reporting are marked failed, so the app
// does not show them as running forever.
Schedule::command('system-jobs:fail-stalled-imports')
    ->everyFiveMinutes()
    ->withoutOverlapping(300)
    ->runInBackground()
    ->onOneServer();

// Push notifications: queue pushes that were lost between saving the
// in-app notification and queuing its push (see docs/notifications.md).
Schedule::command('notifications:push-sweep')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();

// Student notifications for results, announcements and events whose
// publication time has come (published now or scheduled).
Schedule::command('notifications:send-due')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->onOneServer();

// Course materials: files of unfinished uploads and of deleted materials.
Schedule::command('course-materials:clean')
    ->hourly()
    ->withoutOverlapping(60)
    ->runInBackground()
    ->onOneServer();

Schedule::command('model:prune', ['--model' => [\App\Models\PushDelivery::class]])
    ->dailyAt('03:15')
    ->timezone('Africa/Douala')
    ->onOneServer();
