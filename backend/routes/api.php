<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerInteractionController;
use App\Http\Controllers\FavoriteController;
use App\Http\Controllers\FoodCategoryController;
use App\Http\Controllers\OwnerAnalyticsController;
use App\Http\Controllers\OwnerApplicationController;
use App\Http\Controllers\OwnerMenuItemController;
use App\Http\Controllers\OwnerRestaurantCategoryController;
use App\Http\Controllers\OwnerRestaurantController;
use App\Http\Controllers\OwnerReviewController;
use App\Http\Controllers\OwnerRoiRecordController;
use App\Http\Controllers\RestaurantController;
use App\Http\Controllers\RestaurantMapController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\UserPreferenceController;
use Illuminate\Support\Facades\Route;

/*
 * Public registration only ever creates customers or (pending) restaurant owners.
 * There is deliberately no route that creates an administrator.
 */
Route::middleware('throttle:10,1')->group(function () {
    Route::post('/register/customer', [AuthController::class, 'registerCustomer'])->name('register.customer');
    Route::post('/register/restaurant-owner', [AuthController::class, 'registerRestaurantOwner'])->name('register.restaurant-owner');
    Route::post('/login', [AuthController::class, 'login'])->name('login');
});

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', [AuthController::class, 'user'])->name('user');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Owners can always see their own application, whatever its status.
    Route::get('/owner/application-status', [OwnerApplicationController::class, 'show'])
        ->middleware('role:restaurant_owner')
        ->name('owner.application-status');

    // Everything below requires an approved account (customers and admins are approved on creation).
    Route::middleware('approved')->group(function () {
        Route::get('/food-categories', [FoodCategoryController::class, 'index'])->name('food-categories.index');
        Route::get('/restaurants/map', [RestaurantMapController::class, 'index'])->name('restaurants.map');

        Route::middleware('role:customer')->prefix('user/preferences')->name('user.preferences.')->group(function () {
            Route::get('/', [UserPreferenceController::class, 'show'])->name('show');
            Route::post('/', [UserPreferenceController::class, 'store'])->name('store');
        });

        Route::middleware('role:customer')->prefix('customer')->name('customer.')->group(function () {
            Route::get('/discover', [CustomerController::class, 'discover'])->name('discover');
            Route::get('/chatbot', [CustomerController::class, 'chatbot'])->name('chatbot');
            Route::get('/restaurants/{id}', [CustomerController::class, 'restaurant'])
                ->whereNumber('id')
                ->name('restaurants.show');

            Route::get('/favorites', [FavoriteController::class, 'index'])->name('favorites.index');
            Route::put('/restaurants/{id}/favorite', [FavoriteController::class, 'store'])->whereNumber('id')->name('favorites.store');
            Route::delete('/restaurants/{id}/favorite', [FavoriteController::class, 'destroy'])->whereNumber('id')->name('favorites.destroy');

            Route::get('/restaurants/{id}/reviews', [ReviewController::class, 'index'])->whereNumber('id')->name('reviews.index');
            Route::put('/restaurants/{id}/review', [ReviewController::class, 'update'])->whereNumber('id')->middleware('throttle:20,1')->name('reviews.update');
            Route::delete('/restaurants/{id}/review', [ReviewController::class, 'destroy'])->whereNumber('id')->name('reviews.destroy');

            Route::post('/interactions', [CustomerInteractionController::class, 'store'])->middleware('throttle:120,1')->name('interactions.store');
        });

        Route::middleware('role:restaurant_owner')->prefix('owner')->name('owner.')->group(function () {
            Route::get('/dashboard', [RestaurantController::class, 'dashboard'])->name('dashboard');
            Route::get('/insights', [RestaurantController::class, 'insights'])->name('insights');

            Route::get('/restaurant', [OwnerRestaurantController::class, 'show'])->name('restaurant.show');
            Route::put('/restaurant', [OwnerRestaurantController::class, 'update'])->name('restaurant.update');
            Route::post('/menu-items', [OwnerMenuItemController::class, 'store'])->name('menu-items.store');
            Route::put('/menu-items/{menuItem}', [OwnerMenuItemController::class, 'update'])->whereNumber('menuItem')->name('menu-items.update');
            Route::delete('/menu-items/{menuItem}', [OwnerMenuItemController::class, 'destroy'])->whereNumber('menuItem')->name('menu-items.destroy');

            Route::get('/restaurant/categories', [OwnerRestaurantCategoryController::class, 'show'])->name('restaurant.categories.show');
            Route::put('/restaurant/categories', [OwnerRestaurantCategoryController::class, 'update'])->name('restaurant.categories.update');

            Route::get('/reviews', [OwnerReviewController::class, 'index'])->name('reviews.index');
            Route::get('/analytics/engagement', [OwnerAnalyticsController::class, 'engagement'])->name('analytics.engagement');

            Route::get('/roi-records', [OwnerRoiRecordController::class, 'index'])->name('roi-records.index');
            Route::post('/roi-records', [OwnerRoiRecordController::class, 'store'])->name('roi-records.store');
            Route::put('/roi-records/{roiRecord}', [OwnerRoiRecordController::class, 'update'])->whereNumber('roiRecord')->name('roi-records.update');
            Route::delete('/roi-records/{roiRecord}', [OwnerRoiRecordController::class, 'destroy'])->whereNumber('roiRecord')->name('roi-records.destroy');
        });

        Route::middleware('role:admin')->prefix('admin')->name('admin.')->group(function () {
            Route::get('/dashboard', [Admin\DashboardController::class, 'index'])->name('dashboard');
            Route::put('/account', [Admin\AccountController::class, 'update'])->name('account.update');

            Route::get('/applications', [Admin\ApplicationController::class, 'index'])->name('applications.index');
            Route::get('/applications/{id}', [Admin\ApplicationController::class, 'show'])->whereNumber('id')->name('applications.show');
            Route::patch('/applications/{id}/approve', [Admin\ApplicationController::class, 'approve'])->whereNumber('id')->name('applications.approve');
            Route::patch('/applications/{id}/reject', [Admin\ApplicationController::class, 'reject'])->whereNumber('id')->name('applications.reject');

            Route::get('/restaurants', [Admin\RestaurantController::class, 'index'])->name('restaurants.index');

            Route::get('/users', [Admin\UserController::class, 'index'])->name('users.index');
            Route::patch('/users/{id}/suspend', [Admin\UserController::class, 'suspend'])->whereNumber('id')->name('users.suspend');
            Route::patch('/users/{id}/reactivate', [Admin\UserController::class, 'reactivate'])->whereNumber('id')->name('users.reactivate');

            Route::get('/food-categories', [Admin\FoodCategoryController::class, 'index'])->name('food-categories.index');
            Route::get('/activity-logs', [Admin\ActivityLogController::class, 'index'])->name('activity-logs.index');

            Route::get('/reviews', [Admin\ReviewController::class, 'index'])->name('reviews.index');
            Route::delete('/reviews/{id}', [Admin\ReviewController::class, 'destroy'])->whereNumber('id')->name('reviews.destroy');
        });
    });
});
