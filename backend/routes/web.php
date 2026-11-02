<?php

use Illuminate\Support\Facades\Route;

/*
| The user interface lives in the separate React app (../frontend).
| Browser visits to the API server are sent there.
*/
Route::get('/', function () {
    return redirect()->away(config('app.frontend_url'));
});
