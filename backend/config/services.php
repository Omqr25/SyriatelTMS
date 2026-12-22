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

    'turnstile' => [
        'secret' => env('TURNSTILE_SECRET_KEY'),
        'hostname' => env('TURNSTILE_HOSTNAME'),
    ],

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

    'fcm' => [
        'server_key' => env('FIREBASE_SERVER_KEY'),
    ],

    'matching' => [
        'url' => env('MATCHING_SERVICE_URL'),
        'api_key' => env('MATCHING_SERVICE_API_KEY'),
        'bearer_token' => env('MATCHING_SERVICE_BEARER_TOKEN'),
        'review_programs' => env('MATCHING_REVIEW_PROGRAMS'),
        'publishers' => env('MATCHING_TERMINOLOGY_PUBLISHERS', ''),
        'suggestions_enabled' => filter_var(env('MATCHING_SUGGESTIONS_ENABLED', false), FILTER_VALIDATE_BOOL),
        'review_only' => env('MATCHING_REVIEW_ONLY', false),
        'shadow_enabled' => filter_var(env('ELIGIBILITY_SHADOW_ENABLED', false), FILTER_VALIDATE_BOOL),
        'run_timeout' => max(195, (int) env('MATCHING_RUN_TIMEOUT', 1800)),
    ],

];
