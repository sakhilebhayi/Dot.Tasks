<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Email-worthy events go to Dot.Notify's ingest API (server to server, queued). The URL and the secret must
    // both be set or nothing is sent. The secret is this app's NOTIFY_INGEST_SECRET_<PLATFORM KEY> value in
    // Dot.Notify's .env, and the platform key is how Notify knows which secret to check.
    'notify' => [
        'url' => env('NOTIFY_INGEST_URL'),
        'secret' => env('NOTIFY_INGEST_SECRET'),
        'platform' => env('NOTIFY_PLATFORM_KEY', 'tasks'),
        'timeout' => 5,
    ],

    // Daily aggregate snapshots published to Dot.Analytics (POST {url}, full URL ending /api/ingest/snapshots).
    // Both url and secret must be set or nothing is sent. The secret is the value of Analytics'
    // ANALYTICS_INGEST_SECRET_<PLATFORM KEY> setting; the platform key is how Analytics knows which secret to check.
    'analytics' => [
        'url' => env('ANALYTICS_INGEST_URL'),
        'secret' => env('ANALYTICS_INGEST_SECRET'),
        'platform' => env('ANALYTICS_PLATFORM_KEY', 'tasks'),
        'timeout' => 5,
    ],

    // Dot.Files platform file API. FILES_PLATFORM_SECRET here equals DOT_SERVICE_SECRET_TASKS on Dot.Files.
    'files' => [
        'url' => env('FILES_API_URL', 'https://files.infodot.co.za'),
        'secret' => env('FILES_PLATFORM_SECRET'),
        'platform' => env('FILES_PLATFORM_KEY', 'tasks'),
        'folder' => env('FILES_FOLDER', 'Dot.Tasks'),
        'timeout' => (int) env('FILES_TIMEOUT', 20),
    ],

    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY', ''),
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),
        'version' => env('ANTHROPIC_VERSION', '2026-10-21'),
        'timeout' => (int) env('ANTHROPIC_TIMEOUT', 60),
        // Input plus output tokens a month for EACH company (team), so one company cannot use up AI for the others.
        // AI stays off while this is 0.
        'monthly_token_cap' => (int) env('ANTHROPIC_MONTHLY_TOKEN_CAP', 0),
        // AI calls (suggest subtasks, summarise) one person may make a minute.
        'per_user_per_minute' => (int) env('ANTHROPIC_PER_USER_PER_MINUTE', 10),
    ],

];
