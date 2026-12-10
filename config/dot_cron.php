<?php

// Owner order 2026-11-27: until the whole Dot ecosystem is built, the shared host runs only scheduled work that
// sends email and notifications (plus queue workers that deliver queued mail and the heartbeats the watchdogs
// read). Everything else, nightly backups included, is paused. Restart: DOT_CRON_ESSENTIAL_ONLY=false, then
// `php artisan config:cache`. See App\Support\EssentialCron and `php artisan dot:cron-status`.
return [
    'essential_only' => (bool) env('DOT_CRON_ESSENTIAL_ONLY', true),

    // Kept on every platform: queue workers deliver queued email and notifications; heartbeats keep the
    // scheduler watchdogs quiet.
    'always' => [
        'queue:work',
        'heartbeat',
    ],

    // This platform's scheduled jobs that send email or notifications (matched against the command or name).
    'essential' => [
        'tasks:check-due-soon',
        // Rules send notifications (a "notify" or "assign" action, approval requests, mentions in a rule comment and
        // the "a rule did not run" notice). Paused, delayed and retried runs waited forever (EA-3 E-01, owner-approved).
        'tasks:run-rules',
        // Business workspace W4: feeds the company's activity and notifications centre on InfoDot (no email; listed here because
        // the workspace's notices are what it carries). Remove this line to pause it with the other jobs.
        'tasks:report-activity',
    ],
];
