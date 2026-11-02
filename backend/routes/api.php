<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\RestaurantController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:10,1')->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->name('register');
    Route::post('/login', [AuthController::class, 'login'])->name('login');
});

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', [AuthController::class, 'user'])->name('user');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::middleware('role:customer')->prefix('customer')->name('customer.')->group(function () {
        Route::get('/discover', [CustomerController::class, 'discover'])->name('discover');
        Route::get('/chatbot', [CustomerController::class, 'chatbot'])->name('chatbot');
        Route::get('/restaurants/{id}', [CustomerController::class, 'restaurant'])
            ->whereNumber('id')
            ->name('restaurants.show');
    });

    Route::middleware('role:restaurant_staff')->prefix('owner')->name('owner.')->group(function () {
        Route::get('/dashboard', [RestaurantController::class, 'dashboard'])->name('dashboard');
        Route::get('/insights', [RestaurantController::class, 'insights'])->name('insights');
    });
});
