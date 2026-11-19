<?php

namespace App\Services\Recommendations;

use Illuminate\Support\Collection;

/**
 * A Discover feed: ranked restaurants and, picked from the same eligible restaurants,
 * ranked individual dishes.
 */
final readonly class RecommendationFeed
{
    /**
     * @param  Collection<int, Recommendation>  $restaurants
     * @param  Collection<int, DishRecommendation>  $dishes
     */
    public function __construct(
        public Collection $restaurants,
        public Collection $dishes,
    ) {}
}
