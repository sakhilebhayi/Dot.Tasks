<?php

use App\Http\Controllers\SchedulerProbeController;
use App\Jobs\QueueHeartbeat;
use App\Models\AiBreakdownLog;
use App\Models\AuditEvent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

// Heartbeats that /up/scheduler and the Guardian read: the first proves cron fires, the second that a worker drains jobs.
Schedule::call(fn () => Cache::forever(SchedulerProbeController::SCHEDULER_KEY, now()->toIso8601String()))
    ->everyMinute()
    ->name('scheduler-heartbeat');
Schedule::job(new QueueHeartbeat)->everyFiveMinutes()->name('queue-heartbeat');

// Dot.Tasks scheduled tasks
Schedule::command('tasks:check-due-soon')->dailyAt('07:00');
Schedule::command('tasks:run-rules')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('tasks:detect-escalation-candidates')->dailyAt('07:30');

// Business workspace W4: each linked company's overdue and due-today tasks go to its InfoDot workspace (nothing while Dot Connect is off).
Schedule::command('tasks:report-activity')->hourlyAt(5)->withoutOverlapping()->onOneServer();

// Publish each company's daily aggregate numbers to Dot.Analytics (nothing happens until ANALYTICS_INGEST_URL and
// ANALYTICS_INGEST_SECRET are both set). Quiet hour, UTC, because the snapshot is dated by its UTC day.
Schedule::command('tasks:publish-metrics')->dailyAt('02:10')->timezone('UTC')->withoutOverlapping();

// The audit log keeps TASKS_AUDIT_MONTHS (default 24); records of AI calls keep TASKS_AI_LOG_DAYS (default 180).
Schedule::command('model:prune', ['--model' => [AuditEvent::class, AiBreakdownLog::class]])->dailyAt('03:30')->timezone('UTC')->withoutOverlapping();

// Delete for good what has been on the Removed page longer than REMOVED_RETENTION_DAYS (default 90).
// `php artisan tasks:purge-removed --dry-run` reports without deleting.
Schedule::command('tasks:purge-removed')->dailyAt('03:10')->timezone('UTC')->withoutOverlapping();

// Read notifications go after 90 days, unread after 180 (EA-3 E-13). Maintenance, so paused under the essential-only
// cron order like the other clean-ups. `php artisan tasks:prune-notifications --dry-run` reports without deleting.
// EA-7 (O-07): failed jobs are kept for 30 days and then removed (not in the essential-only order, so it waits for the owner's cron decision).
Schedule::command('queue:prune-failed', ['--hours' => 720])->dailyAt('04:10')->timezone('UTC')->withoutOverlapping();
Schedule::command('tasks:prune-notifications')->dailyAt('03:50')->timezone('UTC')->withoutOverlapping();
