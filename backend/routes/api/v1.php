<?php

use App\Enums\TokenAbility;
use App\Http\Controllers\Admin;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChatbotController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerInteractionController;
use App\Http\Controllers\FavoriteController;
use App\Http\Controllers\FoodCategoryController;
use App\Http\Controllers\GoogleAuthController;
use App\Http\Controllers\LearnedPreferenceController;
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

// Which sign-in providers are switched on (the login page shows "Continue with Google" if so).
Route::get('/auth/providers', [GoogleAuthController::class, 'providers'])->middleware('throttle:60,1')->name('auth.providers');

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
        ->middleware(TokenAbility::OwnRestaurantRead->middleware())->name('owner.application-status');

    // Everything below requires an approved account (customers and admins are approved on creation).
    Route::middleware('approved')->group(function () {
        Route::get('/food-categories', [FoodCategoryController::class, 'index'])->middleware(TokenAbility::CatalogRead->middleware())->name('food-categories.index');
        Route::get('/restaurants/map', [RestaurantMapController::class, 'index'])->middleware(TokenAbility::CatalogRead->middleware())->name('restaurants.map');

        // Customers' and owners' own account details. Administrators use /admin/account.
        Route::middleware(['role:customer,restaurant_owner', 'throttle:20,1', TokenAbility::AccountUpdate->middleware()])->prefix('user')->name('user.')->group(function () {
            Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
            Route::put('/password', [ProfileController::class, 'updatePassword'])->name('password.update');
        });

        Route::middleware('role:customer')->prefix('user/preferences')->name('user.preferences.')->group(function () {
            Route::get('/', [UserPreferenceController::class, 'show'])->middleware(TokenAbility::PreferencesRead->middleware())->name('show');
            Route::post('/', [UserPreferenceController::class, 'store'])->middleware(TokenAbility::PreferencesWrite->middleware())->name('store');
        });

        Route::middleware('role:customer')->prefix('customer')->name('customer.')->group(function () {
            Route::get('/discover', [CustomerController::class, 'discover'])->middleware(TokenAbility::RestaurantsRead->middleware())->name('discover');

            Route::get('/chatbot', [ChatbotController::class, 'show'])->middleware(TokenAbility::ChatbotUse->middleware())->name('chatbot');
            Route::post('/chatbot/messages', [ChatbotController::class, 'message'])->middleware('throttle:30,1')->middleware(TokenAbility::ChatbotUse->middleware())->name('chatbot.messages');
            Route::delete('/chatbot/conversations/{conversation}', [ChatbotController::class, 'forget'])->middleware('throttle:30,1')->middleware(TokenAbility::ChatbotUse->middleware())->name('chatbot.conversations.forget');

            Route::get('/restaurants', [RestaurantBrowseController::class, 'index'])->middleware(TokenAbility::RestaurantsRead->middleware())->name('restaurants.index');
            Route::get('/restaurants/{id}', [CustomerController::class, 'restaurant'])
                ->whereNumber('id')
                ->middleware(TokenAbility::RestaurantsRead->middleware())->name('restaurants.show');

            Route::get('/favorites', [FavoriteController::class, 'index'])->middleware(TokenAbility::FavoritesRead->middleware())->name('favorites.index');
            Route::put('/restaurants/{id}/favorite', [FavoriteController::class, 'store'])->whereNumber('id')->middleware(TokenAbility::FavoritesWrite->middleware())->name('favorites.store');
            Route::delete('/restaurants/{id}/favorite', [FavoriteController::class, 'destroy'])->whereNumber('id')->middleware(TokenAbility::FavoritesWrite->middleware())->name('favorites.destroy');

            Route::get('/restaurants/{id}/reviews', [ReviewController::class, 'index'])->whereNumber('id')->middleware(TokenAbility::RestaurantsRead->middleware())->name('reviews.index');
            Route::put('/restaurants/{id}/review', [ReviewController::class, 'update'])->whereNumber('id')->middleware('throttle:20,1')->middleware(TokenAbility::ReviewsWrite->middleware())->name('reviews.update');
            Route::delete('/restaurants/{id}/review', [ReviewController::class, 'destroy'])->whereNumber('id')->middleware(TokenAbility::ReviewsWrite->middleware())->name('reviews.destroy');
            Route::post('/reviews/{id}/report', [ReviewReportController::class, 'store'])->whereNumber('id')->middleware('throttle:10,1')->middleware(TokenAbility::ReviewsWrite->middleware())->name('reviews.report');

            Route::post('/interactions', [CustomerInteractionController::class, 'store'])->middleware('throttle:120,1')->middleware(TokenAbility::InteractionsWrite->middleware())->name('interactions.store');

            Route::get('/learned-preferences', [LearnedPreferenceController::class, 'show'])->middleware(TokenAbility::PreferencesRead->middleware())->name('learned-preferences.show');
            Route::put('/learned-preferences/settings', [LearnedPreferenceController::class, 'update'])->middleware('throttle:20,1')->middleware(TokenAbility::PreferencesWrite->middleware())->name('learned-preferences.update');
            Route::delete('/learned-preferences', [LearnedPreferenceController::class, 'destroy'])->middleware('throttle:10,1')->middleware(TokenAbility::PreferencesWrite->middleware())->name('learned-preferences.destroy');
        });

        Route::middleware('role:restaurant_owner')->prefix('owner')->name('owner.')->group(function () {
            Route::get('/dashboard', [RestaurantController::class, 'dashboard'])->middleware(TokenAbility::OwnRestaurantRead->middleware())->name('dashboard');
            Route::get('/insights', [RestaurantController::class, 'insights'])->middleware(TokenAbility::OwnRestaurantRead->middleware())->name('insights');

            Route::get('/restaurant', [OwnerRestaurantController::class, 'show'])->middleware(TokenAbility::OwnRestaurantRead->middleware())->name('restaurant.show');
            Route::put('/restaurant', [OwnerRestaurantController::class, 'update'])->middleware(TokenAbility::OwnRestaurantUpdate->middleware())->name('restaurant.update');
            Route::post('/restaurant/image', [OwnerRestaurantController::class, 'uploadImage'])->middleware('throttle:20,1')->middleware(TokenAbility::OwnRestaurantUpdate->middleware())->name('restaurant.image.store');
            Route::delete('/restaurant/image', [OwnerRestaurantController::class, 'deleteImage'])->middleware(TokenAbility::OwnRestaurantUpdate->middleware())->name('restaurant.image.destroy');

            Route::post('/menu-items', [OwnerMenuItemController::class, 'store'])->middleware(TokenAbility::OwnMenuItemsCreate->middleware())->name('menu-items.store');
            Route::put('/menu-items/{menuItem}', [OwnerMenuItemController::class, 'update'])->whereNumber('menuItem')->middleware(TokenAbility::OwnMenuItemsUpdate->middleware())->name('menu-items.update');
            // Partial update: only the fields sent change (e.g. just is_available or price).
            Route::patch('/menu-items/{menuItem}', [OwnerMenuItemController::class, 'update'])->whereNumber('menuItem')->middleware(TokenAbility::OwnMenuItemsUpdate->middleware())->name('menu-items.patch');
            Route::delete('/menu-items/{menuItem}', [OwnerMenuItemController::class, 'destroy'])->whereNumber('menuItem')->middleware(TokenAbility::OwnMenuItemsDelete->middleware())->name('menu-items.destroy');
            Route::post('/menu-items/{menuItem}/image', [OwnerMenuItemController::class, 'uploadImage'])->whereNumber('menuItem')->middleware('throttle:30,1')->middleware(TokenAbility::OwnMenuItemsUpdate->middleware())->name('menu-items.image.store');
            Route::delete('/menu-items/{menuItem}/image', [OwnerMenuItemController::class, 'deleteImage'])->whereNumber('menuItem')->middleware(TokenAbility::OwnMenuItemsUpdate->middleware())->name('menu-items.image.destroy');

            Route::get('/restaurant/categories', [OwnerRestaurantCategoryController::class, 'show'])->middleware(TokenAbility::OwnRestaurantRead->middleware())->name('restaurant.categories.show');
            Route::put('/restaurant/categories', [OwnerRestaurantCategoryController::class, 'update'])->middleware(TokenAbility::OwnRestaurantUpdate->middleware())->name('restaurant.categories.update');

            Route::get('/reviews', [OwnerReviewController::class, 'index'])->middleware(TokenAbility::OwnRestaurantRead->middleware())->name('reviews.index');
            Route::get('/analytics/engagement', [OwnerAnalyticsController::class, 'engagement'])->middleware(TokenAbility::OwnRestaurantRead->middleware())->name('analytics.engagement');

            Route::get('/roi-records', [OwnerRoiRecordController::class, 'index'])->middleware(TokenAbility::OwnRestaurantRead->middleware())->name('roi-records.index');
            Route::post('/roi-records', [OwnerRoiRecordController::class, 'store'])->middleware(TokenAbility::OwnRoiRecordsWrite->middleware())->name('roi-records.store');
            Route::put('/roi-records/{roiRecord}', [OwnerRoiRecordController::class, 'update'])->whereNumber('roiRecord')->middleware(TokenAbility::OwnRoiRecordsWrite->middleware())->name('roi-records.update');
            Route::delete('/roi-records/{roiRecord}', [OwnerRoiRecordController::class, 'destroy'])->whereNumber('roiRecord')->middleware(TokenAbility::OwnRoiRecordsWrite->middleware())->name('roi-records.destroy');
        });

        Route::middleware('role:admin')->prefix('admin')->name('admin.')->group(function () {
            Route::get('/dashboard', [Admin\DashboardController::class, 'index'])->middleware(TokenAbility::AdminRead->middleware())->name('dashboard');

            // Analytics dashboard: one endpoint per section, all sharing the same filters.
            Route::prefix('analytics')->name('analytics.')->middleware(TokenAbility::AdminRead->middleware())->controller(Admin\AnalyticsController::class)->group(function () {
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

            Route::put('/account', [Admin\AccountController::class, 'update'])->middleware(TokenAbility::AdminAccountUpdate->middleware())->name('account.update');

            Route::get('/applications', [Admin\ApplicationController::class, 'index'])->middleware(TokenAbility::AdminRead->middleware())->name('applications.index');
            Route::get('/applications/{id}', [Admin\ApplicationController::class, 'show'])->whereNumber('id')->middleware(TokenAbility::AdminRead->middleware())->name('applications.show');
            Route::patch('/applications/{id}/approve', [Admin\ApplicationController::class, 'approve'])->whereNumber('id')->middleware(TokenAbility::ApplicationsReview->middleware())->name('applications.approve');
            Route::patch('/applications/{id}/reject', [Admin\ApplicationController::class, 'reject'])->whereNumber('id')->middleware(TokenAbility::ApplicationsReview->middleware())->name('applications.reject');

            Route::get('/restaurants', [Admin\RestaurantController::class, 'index'])->middleware(TokenAbility::AdminRead->middleware())->name('restaurants.index');
            Route::post('/restaurants', [Admin\RestaurantController::class, 'store'])->middleware(TokenAbility::RestaurantsManage->middleware())->name('restaurants.store');
            Route::get('/restaurants/assignable', [Admin\RestaurantController::class, 'assignable'])->middleware(TokenAbility::AdminRead->middleware())->name('restaurants.assignable');
            Route::get('/restaurants/assignable-owners', [Admin\RestaurantController::class, 'assignableOwners'])->middleware(TokenAbility::AdminRead->middleware())->name('restaurants.assignable-owners');
            Route::get('/restaurants/{id}', [Admin\RestaurantController::class, 'show'])->whereNumber('id')->middleware(TokenAbility::AdminRead->middleware())->name('restaurants.show');
            Route::put('/restaurants/{id}', [Admin\RestaurantController::class, 'update'])->whereNumber('id')->middleware(TokenAbility::RestaurantsManage->middleware())->name('restaurants.update');
            Route::delete('/restaurants/{id}', [Admin\RestaurantController::class, 'destroy'])->whereNumber('id')->middleware(TokenAbility::RestaurantsManage->middleware())->name('restaurants.destroy');
            Route::patch('/restaurants/{id}/restore', [Admin\RestaurantController::class, 'restore'])->whereNumber('id')->middleware(TokenAbility::RestaurantsManage->middleware())->name('restaurants.restore');
            Route::patch('/restaurants/{id}/suspend', [Admin\RestaurantController::class, 'suspend'])->whereNumber('id')->middleware(TokenAbility::RestaurantsManage->middleware())->name('restaurants.suspend');
            Route::patch('/restaurants/{id}/reactivate', [Admin\RestaurantController::class, 'reactivate'])->whereNumber('id')->middleware(TokenAbility::RestaurantsManage->middleware())->name('restaurants.reactivate');
            Route::put('/restaurants/{id}/owner', [Admin\RestaurantController::class, 'assignOwner'])->whereNumber('id')->middleware(TokenAbility::RestaurantsManage->middleware())->name('restaurants.owner');
            Route::post('/restaurants/{id}/image', [Admin\RestaurantController::class, 'uploadImage'])->whereNumber('id')->middleware(TokenAbility::RestaurantsManage->middleware())->name('restaurants.image.store');
            Route::delete('/restaurants/{id}/image', [Admin\RestaurantController::class, 'deleteImage'])->whereNumber('id')->middleware(TokenAbility::RestaurantsManage->middleware())->name('restaurants.image.destroy');

            Route::get('/menu-items', [Admin\MenuItemController::class, 'index'])->middleware(TokenAbility::AdminRead->middleware())->name('menu-items.index');
            Route::post('/menu-items', [Admin\MenuItemController::class, 'store'])->middleware(TokenAbility::MenuItemsCreate->middleware())->name('menu-items.store');
            Route::put('/menu-items/{id}', [Admin\MenuItemController::class, 'update'])->whereNumber('id')->middleware(TokenAbility::MenuItemsUpdate->middleware())->name('menu-items.update');
            Route::delete('/menu-items/{id}', [Admin\MenuItemController::class, 'destroy'])->whereNumber('id')->middleware(TokenAbility::MenuItemsDelete->middleware())->name('menu-items.destroy');
            Route::patch('/menu-items/{id}/restore', [Admin\MenuItemController::class, 'restore'])->whereNumber('id')->middleware(TokenAbility::MenuItemsUpdate->middleware())->name('menu-items.restore');
            Route::post('/menu-items/{id}/image', [Admin\MenuItemController::class, 'uploadImage'])->whereNumber('id')->middleware(TokenAbility::MenuItemsUpdate->middleware())->name('menu-items.image.store');
            Route::delete('/menu-items/{id}/image', [Admin\MenuItemController::class, 'deleteImage'])->whereNumber('id')->middleware(TokenAbility::MenuItemsUpdate->middleware())->name('menu-items.image.destroy');

            Route::get('/users', [Admin\UserController::class, 'index'])->middleware(TokenAbility::AdminRead->middleware())->name('users.index');
            Route::post('/users/restaurant-owners', [Admin\UserController::class, 'storeOwner'])->middleware('throttle:30,1')->middleware(TokenAbility::UsersManage->middleware())->name('users.restaurant-owners.store');
            Route::get('/users/{id}', [Admin\UserController::class, 'show'])->whereNumber('id')->middleware(TokenAbility::AdminRead->middleware())->name('users.show');
            Route::patch('/users/{id}/suspend', [Admin\UserController::class, 'suspend'])->whereNumber('id')->middleware(TokenAbility::UsersManage->middleware())->name('users.suspend');
            Route::patch('/users/{id}/reactivate', [Admin\UserController::class, 'reactivate'])->whereNumber('id')->middleware(TokenAbility::UsersManage->middleware())->name('users.reactivate');

            Route::get('/food-categories', [Admin\FoodCategoryController::class, 'index'])->middleware(TokenAbility::AdminRead->middleware())->name('food-categories.index');
            Route::post('/food-categories', [Admin\FoodCategoryController::class, 'store'])->middleware(TokenAbility::CategoriesManage->middleware())->name('food-categories.store');
            Route::put('/food-categories/{id}', [Admin\FoodCategoryController::class, 'update'])->whereNumber('id')->middleware(TokenAbility::CategoriesManage->middleware())->name('food-categories.update');
            Route::delete('/food-categories/{id}', [Admin\FoodCategoryController::class, 'destroy'])->whereNumber('id')->middleware(TokenAbility::CategoriesManage->middleware())->name('food-categories.destroy');

            // Audit trails (Gate `view-audit-logs`) and report exports (Gate `export-reports`).
            Route::get('/activity-logs', [Admin\ActivityLogController::class, 'index'])->middleware(['can:view-audit-logs', TokenAbility::AdminRead->middleware()])->name('activity-logs.index');
            Route::get('/activity-logs/export', [Admin\ActivityLogController::class, 'export'])->middleware(['can:export-reports', 'throttle:10,1', TokenAbility::AdminRead->middleware()])->name('activity-logs.export');
            Route::get('/authentication-logs', [Admin\AuthenticationLogController::class, 'index'])->middleware(['can:view-audit-logs', TokenAbility::AdminRead->middleware()])->name('authentication-logs.index');
            Route::get('/authentication-logs/export', [Admin\AuthenticationLogController::class, 'export'])->middleware(['can:export-reports', 'throttle:10,1', TokenAbility::AdminRead->middleware()])->name('authentication-logs.export');
            Route::get('/reports/analytics', [Admin\AnalyticsController::class, 'export'])->middleware(['can:export-reports', 'throttle:10,1', TokenAbility::AdminRead->middleware()])->name('reports.analytics');

            Route::get('/reviews', [Admin\ReviewController::class, 'index'])->middleware(TokenAbility::AdminRead->middleware())->name('reviews.index');
            Route::patch('/reviews/{id}/hide', [Admin\ReviewController::class, 'hide'])->whereNumber('id')->middleware(TokenAbility::ReviewsModerate->middleware())->name('reviews.hide');
            Route::patch('/reviews/{id}/unhide', [Admin\ReviewController::class, 'unhide'])->whereNumber('id')->middleware(TokenAbility::ReviewsModerate->middleware())->name('reviews.unhide');
            Route::patch('/reviews/{id}/dismiss-reports', [Admin\ReviewController::class, 'dismissReports'])->whereNumber('id')->middleware(TokenAbility::ReviewsModerate->middleware())->name('reviews.dismiss-reports');
            Route::delete('/reviews/{id}', [Admin\ReviewController::class, 'destroy'])->whereNumber('id')->middleware(TokenAbility::ReviewsModerate->middleware())->name('reviews.destroy');
        });
    });
});
