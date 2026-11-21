<?php

namespace App\Enums;

/**
 * What a customer did. Each event is one row in `customer_interactions`.
 *
 * Client-reportable events are sent by the frontend (POST /api/customer/interactions);
 * the rest are recorded by the server when the action itself happens, so they can't be
 * faked or double counted from the browser.
 *
 * The first six types are the original ones. Owner engagement analytics and the admin
 * dashboard count exactly the lists they always did (engagement() and dashboard()), so the
 * behavioural events added for adaptive recommendations don't change those numbers.
 */
enum InteractionType: string
{
    case RestaurantView = 'restaurant_view';
    case MenuItemClick = 'menu_item_click';
    case RecommendationClick = 'recommendation_click';
    case Search = 'search';
    case FavoriteAdded = 'favorite_added';
    case ReviewPosted = 'review_posted';

    // Behavioural events (adaptive recommendations).
    case FavoriteRemoved = 'favorite_removed';
    case RestaurantLinkClick = 'restaurant_link_click';
    case RestaurantMenuView = 'restaurant_menu_view';
    case LocationSearch = 'location_search';
    case LocationBrowse = 'location_browse';
    case MapInteraction = 'map_interaction';

    public function label(): string
    {
        return match ($this) {
            self::RestaurantView => 'Restaurant views',
            self::MenuItemClick => 'Menu clicks',
            self::RecommendationClick => 'Recommendation clicks',
            self::Search => 'Searches',
            self::FavoriteAdded => 'Favorites added',
            self::ReviewPosted => 'Reviews posted',
            self::FavoriteRemoved => 'Favorites removed',
            self::RestaurantLinkClick => 'Restaurant contact and map links',
            self::RestaurantMenuView => 'Menus viewed',
            self::LocationSearch => 'Location searches',
            self::LocationBrowse => 'Municipalities explored',
            self::MapInteraction => 'Map pin selections',
        };
    }

    /**
     * Events the frontend may report through the interactions endpoint.
     *
     * @return list<self>
     */
    public static function clientReportable(): array
    {
        return [
            self::RestaurantView,
            self::MenuItemClick,
            self::RecommendationClick,
            self::RestaurantLinkClick,
            self::RestaurantMenuView,
            self::LocationBrowse,
            self::MapInteraction,
        ];
    }

    /**
     * Client events that must name a restaurant (all but location browsing).
     *
     * @return list<self>
     */
    public static function restaurantEvents(): array
    {
        return array_values(array_filter(self::clientReportable(), fn (self $type) => $type !== self::LocationBrowse));
    }

    /**
     * Restaurant engagement events counted in the owner analytics.
     *
     * @return list<self>
     */
    public static function engagement(): array
    {
        return [self::RestaurantView, self::MenuItemClick, self::RecommendationClick];
    }

    /**
     * Event types the admin dashboard counts (the original six).
     *
     * @return list<self>
     */
    public static function dashboard(): array
    {
        return [self::RestaurantView, self::MenuItemClick, self::RecommendationClick, self::Search, self::FavoriteAdded, self::ReviewPosted];
    }
}
