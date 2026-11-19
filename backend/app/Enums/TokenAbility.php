<?php

namespace App\Enums;

/**
 * What a personal API token may do. Routes check these with Sanctum's `ability:` middleware.
 *
 * Abilities only narrow access: the role and account-status middleware still apply, so a
 * token can never do more than its user could do in the React app. Requests from the
 * React app itself (session cookie) are not limited by abilities.
 *
 * `:own:` abilities cover only the restaurant owner's own restaurant; the matching ability
 * without `:own:` (e.g. menu-items:update) covers any restaurant and is for administrators.
 */
enum TokenAbility: string
{
    // Every role
    case CatalogRead = 'catalog:read';
    case AccountUpdate = 'account:update';

    // Customers
    case RestaurantsRead = 'restaurants:read';
    case PreferencesRead = 'preferences:read';
    case PreferencesWrite = 'preferences:write';
    case FavoritesRead = 'favorites:read';
    case FavoritesWrite = 'favorites:write';
    case ReviewsWrite = 'reviews:write';
    case ChatbotUse = 'chatbot:use';
    case InteractionsWrite = 'interactions:write';

    // Restaurant owners (their own restaurant only)
    case OwnRestaurantRead = 'restaurant:own:read';
    case OwnRestaurantUpdate = 'restaurant:own:update';
    case OwnMenuItemsCreate = 'menu-items:own:create';
    case OwnMenuItemsUpdate = 'menu-items:own:update';
    case OwnMenuItemsDelete = 'menu-items:own:delete';
    case OwnRoiRecordsWrite = 'roi-records:own:write';

    // Administrators
    case AdminRead = 'admin:read';
    case AdminAccountUpdate = 'admin:account:update';
    case ApplicationsReview = 'applications:review';
    case RestaurantsManage = 'restaurants:manage';
    case MenuItemsCreate = 'menu-items:create';
    case MenuItemsUpdate = 'menu-items:update';
    case MenuItemsDelete = 'menu-items:delete';
    case UsersManage = 'users:manage';
    case CategoriesManage = 'categories:manage';
    case ReviewsModerate = 'reviews:moderate';

    /**
     * Every ability a token of this role is issued with.
     *
     * @return list<self>
     */
    public static function forRole(UserRole $role): array
    {
        return match ($role) {
            UserRole::Customer => [
                self::CatalogRead, self::AccountUpdate,
                self::RestaurantsRead, self::PreferencesRead, self::PreferencesWrite,
                self::FavoritesRead, self::FavoritesWrite, self::ReviewsWrite,
                self::ChatbotUse, self::InteractionsWrite,
            ],
            UserRole::RestaurantOwner => [
                self::CatalogRead, self::AccountUpdate,
                self::OwnRestaurantRead, self::OwnRestaurantUpdate,
                self::OwnMenuItemsCreate, self::OwnMenuItemsUpdate, self::OwnMenuItemsDelete,
                self::OwnRoiRecordsWrite,
            ],
            UserRole::Admin => [
                self::CatalogRead,
                self::AdminRead, self::AdminAccountUpdate, self::ApplicationsReview,
                self::RestaurantsManage, self::MenuItemsCreate, self::MenuItemsUpdate, self::MenuItemsDelete,
                self::UsersManage, self::CategoriesManage, self::ReviewsModerate,
            ],
        };
    }

    /**
     * The ability names for TokenController / createToken().
     *
     * @param  list<self>  $abilities
     * @return list<string>
     */
    public static function names(array $abilities): array
    {
        return array_map(fn (self $ability) => $ability->value, $abilities);
    }

    /**
     * The `ability:` route middleware for this ability.
     */
    public function middleware(): string
    {
        return 'ability:'.$this->value;
    }
}
