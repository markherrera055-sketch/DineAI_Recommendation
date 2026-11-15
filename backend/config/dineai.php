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

];
