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
     * The trained DineAI intent model.
     *
     * driver "local" (default): the model runs inside Laravel from an installed release
     * (config/dineai.php intent_model, php artisan dineai:model:install). No Python needed.
     * driver "service": the FastAPI service in dineai-ml/service (development/comparison).
     *
     * When enabled and the model is unavailable, the chatbot REFUSES to answer (HTTP 503,
     * friendly message) instead of guessing with rules. enabled=false explicitly selects the
     * rule-based interpreter (used by tests that don't involve the model).
     */
    'dineai_ai' => [
        'enabled' => (bool) env('DINEAI_AI_ENABLED', true),
        'driver' => env('DINEAI_AI_DRIVER', 'local'),
        'url' => env('DINEAI_AI_URL', 'http://127.0.0.1:8010'),
        'token' => env('DINEAI_AI_TOKEN'),
        'timeout' => (float) env('DINEAI_AI_TIMEOUT', 3),
        // After a failed call, skip the service for this many seconds instead of
        // making every customer wait for another timeout.
        'retry_after' => (int) env('DINEAI_AI_RETRY_AFTER', 30),
    ],

    /*
     * "Continue with Google" (Laravel Socialite, App\Http\Controllers\GoogleAuthController).
     * Off until both the client id and secret are set. Create an OAuth 2.0 Client ID (type
     * "Web application") in Google Cloud Console and add the redirect URI below.
     */
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api/auth/google/callback'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
