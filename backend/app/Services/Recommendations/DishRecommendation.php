<?php

namespace App\Services\Recommendations;

use App\Models\MenuItem;
use App\Models\Restaurant;

/**
 * One recommended dish: the dish, the restaurant serving it, and why it was picked.
 */
final readonly class DishRecommendation
{
    /**
     * @param  int|null  $match  dish preference match 0–100 (see DishRecommender), null without preferences
     * @param  float  $rankScore  0–1, used only for ordering
     * @param  list<array{factor: string, text: string}>  $reasons
     */
    public function __construct(
        public MenuItem $dish,
        public Restaurant $restaurant,
        public ?int $match,
        public float $rankScore,
        public array $reasons,
        public ?float $distanceKm,
    ) {}
}
