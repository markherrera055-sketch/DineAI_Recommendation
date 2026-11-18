<?php

namespace App\Enums;

/**
 * The customer screen an interaction came from.
 */
enum InteractionSource: string
{
    case Discover = 'discover';
    case Chatbot = 'chatbot';
    case Map = 'map';
    case RestaurantPage = 'restaurant_page';
    case Favorites = 'favorites';
    case Browse = 'browse';

    public function label(): string
    {
        return match ($this) {
            self::Discover => 'Discover',
            self::Chatbot => 'Chatbot',
            self::Map => 'Explore Map',
            self::RestaurantPage => 'Restaurant page',
            self::Favorites => 'Favorites',
            self::Browse => 'Browse restaurants',
        };
    }
}
