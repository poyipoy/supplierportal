<?php

use App\Models\AuthAuditLog;
use App\Models\AuthReconnectGrant;
use App\Models\AuthRememberToken;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('model:prune', ['--model' => [AuthAuditLog::class]])
    ->dailyAt('02:10')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();

Schedule::command('model:prune', ['--model' => [AuthRememberToken::class]])
    ->dailyAt('02:15')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();

Schedule::command('model:prune', ['--model' => [AuthReconnectGrant::class]])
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

// From 17:00 the day after, so documents handed over late on Wednesday can still be entered.
Schedule::command('local-invoices:process-missed-deliveries')
    ->cron('0 17-23 * * *')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->when(fn () => (bool) config('business_calendar.missed_delivery_enabled', true))
    ->withoutOverlapping();

// Every day in December until next year's office holidays are listed; each user is told once.
Schedule::command('business-holidays:remind-missing-year')
    ->cron('0 8 * 12 *')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();

Schedule::command('supplier-audits:notify-invoice-blocked')
    ->dailyAt('00:10')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();

Schedule::command('scorecards:snapshot-monthly')
    ->monthlyOn(1, '01:30')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();

Schedule::command('negotiations:verify-audit')
    ->dailyAt('02:45')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();

Schedule::command('negotiations:expire-due')
    ->everyFifteenMinutes()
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

// failed_jobs is the dead letter queue; its payloads and traces are kept for
// queue.failed.retention_hours (default 14 days) and no longer.
Schedule::command('queue:prune-failed', ['--hours' => (int) config('queue.failed.retention_hours', 336)])
    ->dailyAt('02:25')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();

// Alerts (queue log channel, ERROR) on a stalled queue or a burst of failures.
Schedule::command('dlq:inspect --health')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Long-running background-eligible tasks stay last so that when a shared host
// disables proc_open and commands execute sequentially in-process, all fast due
// tasks complete first.
Schedule::command('geoip:sync')
    ->cron('0 3 * * 3,6')
    ->timezone(config('app.business_timezone', 'Asia/Jakarta'))
    ->when(fn () => (bool) config('supplier_registration.geo.enabled', false))
    ->runInBackground()
    ->withoutOverlapping(30);

// Fallback single-process worker for hosts without separate worker crons.
// Realtime pushes first; --timeout matches the longest job (exports, 600 s).
// Runs in the background when proc_open is available, or synchronously at the
// end of schedule:run when shared hosting disables proc_open (dedicated cPanel
// worker crons remain preferred). Mutex outlives one --max-time cycle plus one job.
Schedule::command('queue:work --queue=default,imports,exports --max-time=50 --tries=3 --timeout=600 --backoff=30,120')
    ->everyMinute()
    ->when(fn () => (bool) config('queue.cpanel_cron_worker', false))
    ->runInBackground()
    ->withoutOverlapping(15);
