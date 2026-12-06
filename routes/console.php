<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('model:prune --model="App\\Models\\AuthAuditLog"')
    ->dailyAt('02:10')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();

Schedule::command('model:prune --model="App\\Models\\AuthRememberToken"')
    ->dailyAt('02:15')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();

Schedule::command('model:prune --model="App\\Models\\AuthReconnectGrant"')
    ->dailyAt('02:18')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();

Schedule::command('exports:cleanup')
    ->dailyAt('02:20')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();

Schedule::command('imports:cleanup')
    ->dailyAt('02:30')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();

Schedule::command('passport:purge')
    ->dailyAt('02:40')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->when(fn () => config('sso.enabled'))
    ->withoutOverlapping();

Schedule::command('local-invoices:send-delivery-reminders')
    ->dailyAt('08:00')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();

Schedule::command('supplier-audits:notify-invoice-blocked')
    ->dailyAt('00:10')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();

// Enforcement already treats due schedules as active; this only persists the transition.
Schedule::command('maintenance:activate-due')
    ->everyMinute()
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();

Schedule::command('po-documents:reconcile')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('sla:watchdog')
    ->hourly()
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->when(fn () => (bool) config('sla_monitors.enabled', true))
    ->withoutOverlapping();

Schedule::command('storage:inode-guard --hours=2')
    ->hourly()
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();

Schedule::command('queue:work --queue=exports,imports,default --stop-when-empty --max-time=50 --tries=3')
    ->everyMinute()
    ->when(fn () => (bool) config('queue.cpanel_cron_worker', false))
    ->withoutOverlapping(2);
