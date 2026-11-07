<?php

namespace App\Enums;

/**
 * What a customer did with a restaurant. Each event is one row in `customer_interactions`
 * and feeds the restaurant owner's engagement analytics.
 */
enum InteractionType: string
{
    case RestaurantView = 'restaurant_view';
    case MenuItemClick = 'menu_item_click';
    case RecommendationClick = 'recommendation_click';

    public function label(): string
    {
        return match ($this) {
            self::RestaurantView => 'Restaurant views',
            self::MenuItemClick => 'Menu clicks',
            self::RecommendationClick => 'Recommendation clicks',
        };
    }
}
