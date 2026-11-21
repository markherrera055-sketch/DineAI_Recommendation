<?php

namespace App\Enums;

/**
 * What a learned behavioural score is about (`user_behavior_scores.dimension`).
 * The subject key is the record id, or the municipality value for Municipality.
 */
enum BehaviorDimension: string
{
    case Category = 'category';
    case MenuItem = 'menu_item';
    case Restaurant = 'restaurant';
    case Municipality = 'municipality';

    public function label(): string
    {
        return match ($this) {
            self::Category => 'Food categories',
            self::MenuItem => 'Dishes',
            self::Restaurant => 'Restaurants',
            self::Municipality => 'Areas you explore',
        };
    }
}
