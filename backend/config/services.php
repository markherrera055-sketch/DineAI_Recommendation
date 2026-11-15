<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    /*
     * The DineAI intent/entity service (dineai-ml/service). When it is disabled or
     * unreachable the chatbot falls back to the rule-based MessageInterpreter.
     */
    'dineai_ai' => [
        'enabled' => (bool) env('DINEAI_AI_ENABLED', true),
        'url' => env('DINEAI_AI_URL', 'http://127.0.0.1:8010'),
        'token' => env('DINEAI_AI_TOKEN'),
        'timeout' => (float) env('DINEAI_AI_TIMEOUT', 3),
        // After a failed call, skip the service for this many seconds instead of
        // making every customer wait for another timeout.
        'retry_after' => (int) env('DINEAI_AI_RETRY_AFTER', 30),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
