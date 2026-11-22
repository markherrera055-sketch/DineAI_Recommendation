<?php

use App\Http\Controllers\GoogleAuthController;
use Illuminate\Support\Facades\Route;

/*
| The user interface lives in the separate React app (../frontend).
| Browser visits to the API server are sent there.
*/
Route::get('/', function () {
    return redirect()->away(config('app.frontend_url'));
});

/*
| "Continue with Google". These are full-page browser redirects (to Google and back), so
| they use the web middleware (session for the OAuth state, then the signed-in session).
| They sit under /api so the production .htaccess sends them to Laravel. Register
| {APP_URL}/api/auth/google/callback as the redirect URI in Google Cloud Console.
| Like every API route, they are also served under /api/v1 (see routes/api.php).
*/
foreach (['' => '', 'v1/' => 'v1.'] as $version => $namePrefix) {
    Route::prefix("api/{$version}auth/google")->name("{$namePrefix}auth.google.")->middleware('throttle:20,1')->group(function () {
        Route::get('/redirect', [GoogleAuthController::class, 'redirect'])->name('redirect');
        Route::get('/callback', [GoogleAuthController::class, 'callback'])->name('callback');
    });
}
