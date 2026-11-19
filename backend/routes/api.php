<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API versions
|--------------------------------------------------------------------------
|
| Every endpoint is defined once per version, in routes/api/{version}.php, and served
| under /api/{version}. Route names carry the version too (e.g. `v1.customer.discover`).
|
| /api/* without a version is an alias of v1, kept so the React frontend and existing
| clients keep working unchanged; it keeps the original, unprefixed route names. New
| integrations should call /api/v1. A future breaking change goes into routes/api/v2.php
| and leaves v1 as it is.
|
*/

Route::prefix('v1')->name('v1.')->group(base_path('routes/api/v1.php'));

Route::group([], base_path('routes/api/v1.php'));
