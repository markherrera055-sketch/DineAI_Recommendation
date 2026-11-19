<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChatbotController;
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
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RestaurantBrowseController;
use App\Http\Controllers\RestaurantController;
use App\Http\Controllers\RestaurantMapController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\ReviewReportController;
use App\Http\Controllers\TokenController;
use App\Http\Controllers\UserPreferenceController;
use Illuminate\Support\Facades\Route;

/*
 * Version 1 of the DineAI API, served under /api/v1 and aliased at /api (see routes/api.php).
 */

/*
 * Public registration only ever creates customers. Restaurant owner accounts are created
 * by the System Admin (POST /admin/users/restaurant-owners) and linked to an existing
 * restaurant; there is deliberately no public route that creates an owner or an administrator.
 */
Route::post('/register/customer', [AuthController::class, 'registerCustomer'])->middleware('throttle:10,1')->name('register.customer');

/*
 * Wrong passwords lock only the email address concerned (3 tries, then 2 minutes; see
 * App\Services\LoginThrottle). The `login` limiter (AppServiceProvider) is a looser per-IP
 * cap against one client trying many different emails.
 */
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('login');
Route::post('/login/lockout', [AuthController::class, 'lockoutStatus'])->middleware('throttle:60,1')->name('login.lockout');

/*
 * Personal API tokens (Authorization: Bearer) for clients that can't use the session cookie.
 * Issuing one shares the login form's per-email lockout and per-IP limiter.
 */
Route::post('/tokens', [TokenController::class, 'store'])->middleware('throttle:login')->name('tokens.store');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', [AuthController::class, 'user'])->name('user');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Listing and revoking your own tokens always works, whatever the account's status.
    Route::get('/tokens', [TokenController::class, 'index'])->name('tokens.index');
    Route::delete('/tokens/current', [TokenController::class, 'destroyCurrent'])->name('tokens.destroy-current');
    Route::delete('/tokens', [TokenController::class, 'destroyAll'])->name('tokens.destroy-all');
    Route::delete('/tokens/{id}', [TokenController::class, 'destroy'])->whereNumber('id')->name('tokens.destroy');

    // Owners can always see their own application, whatever its status.
    Route::get('/owner/application-status', [OwnerApplicationController::class, 'show'])
        ->middleware('role:restaurant_owner')
        ->name('owner.application-status');

    // Everything below requires an approved account (customers and admins are approved on creation).
    Route::middleware('approved')->group(function () {
        Route::get('/food-categories', [FoodCategoryController::class, 'index'])->name('food-categories.index');
        Route::get('/restaurants/map', [RestaurantMapController::class, 'index'])->name('restaurants.map');

        // Customers' and owners' own account details. Administrators use /admin/account.
        Route::middleware(['role:customer,restaurant_owner', 'throttle:20,1'])->prefix('user')->name('user.')->group(function () {
            Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
            Route::put('/password', [ProfileController::class, 'updatePassword'])->name('password.update');
        });

        Route::middleware('role:customer')->prefix('user/preferences')->name('user.preferences.')->group(function () {
            Route::get('/', [UserPreferenceController::class, 'show'])->name('show');
            Route::post('/', [UserPreferenceController::class, 'store'])->name('store');
        });

        Route::middleware('role:customer')->prefix('customer')->name('customer.')->group(function () {
            Route::get('/discover', [CustomerController::class, 'discover'])->name('discover');

            Route::get('/chatbot', [ChatbotController::class, 'show'])->name('chatbot');
            Route::post('/chatbot/messages', [ChatbotController::class, 'message'])->middleware('throttle:30,1')->name('chatbot.messages');
            Route::delete('/chatbot/conversations/{conversation}', [ChatbotController::class, 'forget'])->middleware('throttle:30,1')->name('chatbot.conversations.forget');

            Route::get('/restaurants', [RestaurantBrowseController::class, 'index'])->name('restaurants.index');
            Route::get('/restaurants/{id}', [CustomerController::class, 'restaurant'])
                ->whereNumber('id')
                ->name('restaurants.show');

            Route::get('/favorites', [FavoriteController::class, 'index'])->name('favorites.index');
            Route::put('/restaurants/{id}/favorite', [FavoriteController::class, 'store'])->whereNumber('id')->name('favorites.store');
            Route::delete('/restaurants/{id}/favorite', [FavoriteController::class, 'destroy'])->whereNumber('id')->name('favorites.destroy');

            Route::get('/restaurants/{id}/reviews', [ReviewController::class, 'index'])->whereNumber('id')->name('reviews.index');
            Route::put('/restaurants/{id}/review', [ReviewController::class, 'update'])->whereNumber('id')->middleware('throttle:20,1')->name('reviews.update');
            Route::delete('/restaurants/{id}/review', [ReviewController::class, 'destroy'])->whereNumber('id')->name('reviews.destroy');
            Route::post('/reviews/{id}/report', [ReviewReportController::class, 'store'])->whereNumber('id')->middleware('throttle:10,1')->name('reviews.report');

            Route::post('/interactions', [CustomerInteractionController::class, 'store'])->middleware('throttle:120,1')->name('interactions.store');
        });

        Route::middleware('role:restaurant_owner')->prefix('owner')->name('owner.')->group(function () {
            Route::get('/dashboard', [RestaurantController::class, 'dashboard'])->name('dashboard');
            Route::get('/insights', [RestaurantController::class, 'insights'])->name('insights');

            Route::get('/restaurant', [OwnerRestaurantController::class, 'show'])->name('restaurant.show');
            Route::put('/restaurant', [OwnerRestaurantController::class, 'update'])->name('restaurant.update');
            Route::post('/restaurant/image', [OwnerRestaurantController::class, 'uploadImage'])->middleware('throttle:20,1')->name('restaurant.image.store');
            Route::delete('/restaurant/image', [OwnerRestaurantController::class, 'deleteImage'])->name('restaurant.image.destroy');

            Route::post('/menu-items', [OwnerMenuItemController::class, 'store'])->name('menu-items.store');
            Route::put('/menu-items/{menuItem}', [OwnerMenuItemController::class, 'update'])->whereNumber('menuItem')->name('menu-items.update');
            // Partial update: only the fields sent change (e.g. just is_available or price).
            Route::patch('/menu-items/{menuItem}', [OwnerMenuItemController::class, 'update'])->whereNumber('menuItem')->name('menu-items.patch');
            Route::delete('/menu-items/{menuItem}', [OwnerMenuItemController::class, 'destroy'])->whereNumber('menuItem')->name('menu-items.destroy');
            Route::post('/menu-items/{menuItem}/image', [OwnerMenuItemController::class, 'uploadImage'])->whereNumber('menuItem')->middleware('throttle:30,1')->name('menu-items.image.store');
            Route::delete('/menu-items/{menuItem}/image', [OwnerMenuItemController::class, 'deleteImage'])->whereNumber('menuItem')->name('menu-items.image.destroy');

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

            // Analytics dashboard: one endpoint per section, all sharing the same filters.
            Route::prefix('analytics')->name('analytics.')->controller(Admin\AnalyticsController::class)->group(function () {
                // Several sections at once (?sections=summary,registrations,...), same filters.
                Route::get('/batch', 'batch')->name('batch');
                Route::get('/summary', 'summary')->name('summary');
                Route::get('/registrations', 'registrations')->name('registrations');
                Route::get('/restaurants', 'restaurants')->name('restaurants');
                Route::get('/food-preferences', 'foodPreferences')->name('food-preferences');
                Route::get('/recommendations', 'recommendations')->name('recommendations');
                Route::get('/engagement', 'engagement')->name('engagement');
                Route::get('/budgets', 'budgets')->name('budgets');
                Route::get('/ratings', 'ratings')->name('ratings');
                Route::get('/top-restaurants', 'topRestaurants')->name('top-restaurants');
            });

            Route::put('/account', [Admin\AccountController::class, 'update'])->name('account.update');

            Route::get('/applications', [Admin\ApplicationController::class, 'index'])->name('applications.index');
            Route::get('/applications/{id}', [Admin\ApplicationController::class, 'show'])->whereNumber('id')->name('applications.show');
            Route::patch('/applications/{id}/approve', [Admin\ApplicationController::class, 'approve'])->whereNumber('id')->name('applications.approve');
            Route::patch('/applications/{id}/reject', [Admin\ApplicationController::class, 'reject'])->whereNumber('id')->name('applications.reject');

            Route::get('/restaurants', [Admin\RestaurantController::class, 'index'])->name('restaurants.index');
            Route::post('/restaurants', [Admin\RestaurantController::class, 'store'])->name('restaurants.store');
            Route::get('/restaurants/assignable', [Admin\RestaurantController::class, 'assignable'])->name('restaurants.assignable');
            Route::get('/restaurants/assignable-owners', [Admin\RestaurantController::class, 'assignableOwners'])->name('restaurants.assignable-owners');
            Route::get('/restaurants/{id}', [Admin\RestaurantController::class, 'show'])->whereNumber('id')->name('restaurants.show');
            Route::put('/restaurants/{id}', [Admin\RestaurantController::class, 'update'])->whereNumber('id')->name('restaurants.update');
            Route::delete('/restaurants/{id}', [Admin\RestaurantController::class, 'destroy'])->whereNumber('id')->name('restaurants.destroy');
            Route::patch('/restaurants/{id}/restore', [Admin\RestaurantController::class, 'restore'])->whereNumber('id')->name('restaurants.restore');
            Route::patch('/restaurants/{id}/suspend', [Admin\RestaurantController::class, 'suspend'])->whereNumber('id')->name('restaurants.suspend');
            Route::patch('/restaurants/{id}/reactivate', [Admin\RestaurantController::class, 'reactivate'])->whereNumber('id')->name('restaurants.reactivate');
            Route::put('/restaurants/{id}/owner', [Admin\RestaurantController::class, 'assignOwner'])->whereNumber('id')->name('restaurants.owner');
            Route::post('/restaurants/{id}/image', [Admin\RestaurantController::class, 'uploadImage'])->whereNumber('id')->name('restaurants.image.store');
            Route::delete('/restaurants/{id}/image', [Admin\RestaurantController::class, 'deleteImage'])->whereNumber('id')->name('restaurants.image.destroy');

            Route::get('/menu-items', [Admin\MenuItemController::class, 'index'])->name('menu-items.index');
            Route::post('/menu-items', [Admin\MenuItemController::class, 'store'])->name('menu-items.store');
            Route::put('/menu-items/{id}', [Admin\MenuItemController::class, 'update'])->whereNumber('id')->name('menu-items.update');
            Route::delete('/menu-items/{id}', [Admin\MenuItemController::class, 'destroy'])->whereNumber('id')->name('menu-items.destroy');
            Route::patch('/menu-items/{id}/restore', [Admin\MenuItemController::class, 'restore'])->whereNumber('id')->name('menu-items.restore');
            Route::post('/menu-items/{id}/image', [Admin\MenuItemController::class, 'uploadImage'])->whereNumber('id')->name('menu-items.image.store');
            Route::delete('/menu-items/{id}/image', [Admin\MenuItemController::class, 'deleteImage'])->whereNumber('id')->name('menu-items.image.destroy');

            Route::get('/users', [Admin\UserController::class, 'index'])->name('users.index');
            Route::post('/users/restaurant-owners', [Admin\UserController::class, 'storeOwner'])->middleware('throttle:30,1')->name('users.restaurant-owners.store');
            Route::get('/users/{id}', [Admin\UserController::class, 'show'])->whereNumber('id')->name('users.show');
            Route::patch('/users/{id}/suspend', [Admin\UserController::class, 'suspend'])->whereNumber('id')->name('users.suspend');
            Route::patch('/users/{id}/reactivate', [Admin\UserController::class, 'reactivate'])->whereNumber('id')->name('users.reactivate');

            Route::get('/food-categories', [Admin\FoodCategoryController::class, 'index'])->name('food-categories.index');
            Route::post('/food-categories', [Admin\FoodCategoryController::class, 'store'])->name('food-categories.store');
            Route::put('/food-categories/{id}', [Admin\FoodCategoryController::class, 'update'])->whereNumber('id')->name('food-categories.update');
            Route::delete('/food-categories/{id}', [Admin\FoodCategoryController::class, 'destroy'])->whereNumber('id')->name('food-categories.destroy');

            Route::get('/activity-logs', [Admin\ActivityLogController::class, 'index'])->name('activity-logs.index');

            Route::get('/reviews', [Admin\ReviewController::class, 'index'])->name('reviews.index');
            Route::patch('/reviews/{id}/hide', [Admin\ReviewController::class, 'hide'])->whereNumber('id')->name('reviews.hide');
            Route::patch('/reviews/{id}/unhide', [Admin\ReviewController::class, 'unhide'])->whereNumber('id')->name('reviews.unhide');
            Route::patch('/reviews/{id}/dismiss-reports', [Admin\ReviewController::class, 'dismissReports'])->whereNumber('id')->name('reviews.dismiss-reports');
            Route::delete('/reviews/{id}', [Admin\ReviewController::class, 'destroy'])->whereNumber('id')->name('reviews.destroy');
        });
    });
});
