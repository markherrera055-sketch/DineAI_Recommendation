<?php

namespace App\Enums;

/**
 * What a customer did. Each event is one row in `customer_interactions`.
 *
 * The first three are restaurant engagement events sent by the frontend and shown in the
 * owner's engagement analytics. The rest are recorded by the server when the action
 * itself happens, so they can't be faked or double counted from the browser.
 */
enum InteractionType: string
{
    case RestaurantView = 'restaurant_view';
    case MenuItemClick = 'menu_item_click';
    case RecommendationClick = 'recommendation_click';
    case Search = 'search';
    case FavoriteAdded = 'favorite_added';
    case ReviewPosted = 'review_posted';

    public function label(): string
    {
        return match ($this) {
            self::RestaurantView => 'Restaurant views',
            self::MenuItemClick => 'Menu clicks',
            self::RecommendationClick => 'Recommendation clicks',
            self::Search => 'Searches',
            self::FavoriteAdded => 'Favorites added',
            self::ReviewPosted => 'Reviews posted',
        };
    }

    /**
     * Events the frontend may report through the interactions endpoint.
     *
     * @return list<self>
     */
    public static function clientReportable(): array
    {
        return [self::RestaurantView, self::MenuItemClick, self::RecommendationClick];
    }

    /**
     * Restaurant engagement events counted in the owner analytics.
     *
     * @return list<self>
     */
    public static function engagement(): array
    {
        return self::clientReportable();
    }
}
