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

];
