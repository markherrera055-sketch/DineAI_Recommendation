<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Initial System Administrator
    |--------------------------------------------------------------------------
    |
    | Used only by `php artisan db:seed --class=AdminSeeder`. Administrators can't
    | register through the API, so this is the one way the first admin is created.
    | Leave ADMIN_PASSWORD empty to have the seeder generate a strong password and
    | print it once in the terminal. Never commit real values.
    |
    */

    'initial_admin' => [
        'name' => env('ADMIN_NAME', 'DineAI Administrator'),
        'email' => env('ADMIN_EMAIL'),
        'password' => env('ADMIN_PASSWORD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Policy
    |--------------------------------------------------------------------------
    |
    | New passwords are also checked against the Have I Been Pwned breach list
    | (only a 5-character hash prefix leaves the server). Set this to false for
    | offline environments; the rest of the policy still applies.
    |
    */

    'passwords' => [
        'check_compromised' => (bool) env('PASSWORD_CHECK_COMPROMISED', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Trained Intent Model (PHP inference)
    |--------------------------------------------------------------------------
    |
    | The chatbot's trained classifier, exported by dineai-ml/export_model.py and installed
    | with `php artisan dineai:model:install <bundle>`. Releases live here, OUTSIDE the
    | public directory (the store refuses to use a publicly served path).
    |
    | pinned_manifest_sha256: optional. When set, only the release whose manifest.json has
    | this SHA-256 may be installed, activated or used.
    | verify_ttl: seconds between full SHA-256 re-checks of the active files (a change of
    | size or modification time always triggers one).
    |
    */

    'intent_model' => [
        'path' => env('DINEAI_MODEL_PATH', storage_path('app/intent-model')),
        'pinned_manifest_sha256' => env('DINEAI_MODEL_MANIFEST_SHA256'),
        'verify_ttl' => (int) env('DINEAI_MODEL_VERIFY_TTL', 21600),
        'log_channel' => env('DINEAI_MODEL_LOG_CHANNEL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Personal API Tokens
    |--------------------------------------------------------------------------
    |
    | Tokens issued by POST /api/v1/tokens expire after this many days unless the client
    | asks for a shorter lifetime (expires_in_days). They never last longer than this.
    | The React app's session login is not affected.
    |
    */

    'api_tokens' => [
        'max_lifetime_days' => (int) env('API_TOKEN_MAX_LIFETIME_DAYS', 30),
    ],

];
