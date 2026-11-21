<?php

namespace App\Services\Recommendations;

use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Services\Recommendations\Hybrid\HybridScore;
use Illuminate\Support\Collection;

/**
 * One ranked recommendation: the restaurant, why it was picked, and its best-fitting dishes.
 */
final readonly class Recommendation
{
    /**
     * @param  int|null  $match  preference match 0–100 (see RecommendationScorer), null without preferences
     * @param  float  $rankScore  0–1, used only for ordering (the hybrid rank when personalised)
     * @param  list<array{factor: string, text: string}>  $reasons
     * @param  Collection<int, MenuItem>  $dishes
     * @param  HybridScore|null  $personalization  how learned interests and similar customers moved it (Discover only)
     */
    public function __construct(
        public Restaurant $restaurant,
        public ?int $match,
        public float $rankScore,
        public array $reasons,
        public Collection $dishes,
        public ?float $distanceKm,
        public ?HybridScore $personalization = null,
    ) {}
}
