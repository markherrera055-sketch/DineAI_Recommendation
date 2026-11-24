<?php

namespace App\Services\Recommendations;

use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Support\Geo;
use Illuminate\Support\Collection;

/**
 * Step 3: how well an eligible restaurant fits the customer. Content-based: it compares
 * the customer's preferences with the restaurant's and its dishes' attributes.
 *
 * PREFERENCE MATCH (the "% match" customers see) is a weighted average over only the
 * factors the customer actually gave, each scored 0–1:
 *
 *  | Factor     | Weight | Score                                                              |
 *  |------------|--------|--------------------------------------------------------------------|
 *  | Category   | 40     | matched preferred categories ÷ min(saved, 3), capped at 1          |
 *  | Budget     | 25     | share of available dishes priced ≤ the budget's upper limit        |
 *  | Location   | 20     | 1 in a preferred municipality, else max(0, 1 − km ÷ 40) from the   |
 *  |            |        | nearest preferred one                                              |
 *  | Attributes | 10     | share of preferred dish attributes found on an affordable dish     |
 *  | History    | 10     | 1 if it shares a category with restaurants the customer saved or   |
 *  |            |        | rated 4★+ (only when such history exists)                          |
 *
 *  match = round(100 × Σ(weight × score) ÷ Σ(weight of the factors given))
 *
 * Preferred categories are the saved ones plus, on Discover, the customer's interest
 * categories (see ImplicitPreferences); the divisor stays the number of saved categories
 * (or of interest categories when none are saved), so a restaurant matching only saved
 * categories scores exactly as without interests, and each interest category it serves
 * counts like one more saved category.
 *
 * A restaurant's categories are its own tags plus the categories of its available dishes.
 * Distance is measured from the device location when shared, otherwise from the town
 * center of the nearest preferred municipality, to the restaurant's map pin (or its town
 * center). With several budget ranges picked, the highest one sets the price cap.
 *
 * RANK SCORE orders the list. It also rewards quality and popularity, which aren't
 * preferences and so aren't part of the match:
 *
 *  rank = 0.70 × match + 0.20 × rating quality + 0.10 × popularity
 *
 *  - rating quality = (bayesian average − 1) ÷ 4, where the bayesian average is
 *    (3 × 3.5 + Σ ratings) ÷ (3 + number of ratings). A restaurant with no ratings gets
 *    the neutral prior 3.5, so new restaurants are ranked fairly instead of excluded.
 *  - popularity = ln(1 + favorites + engagement in the last 30 days) ÷ the highest value
 *    among the candidates (0 when nobody has engaged yet).
 *
 * Without any preferences (shouldn't happen after onboarding) the match is null and
 * rank = 0.67 × rating quality + 0.33 × popularity.
 */
class RecommendationScorer
{
    public const WEIGHTS = [
        'category' => 40,
        'budget' => 25,
        'location' => 20,
        'attributes' => 10,
        'history' => 10,
    ];

    public const DISTANCE_LIMIT_KM = 40;

    public const RATING_PRIOR = 3.5;

    public const RATING_PRIOR_WEIGHT = 3;

    private const CATEGORY_SATURATION = 3;

    /**
     * @return array{
     *     factors: array<string, float>,
     *     match: int|null,
     *     rating_quality: float,
     *     matched_category_ids: list<int>,
     *     matched_interest_ids: list<int>,
     *     category_ids: list<int>,
     *     affordable_count: int,
     *     available_count: int,
     *     distance_km: float|null,
     *     matched_attributes: list<string>,
     *     shares_history: bool,
     * }
     */
    public function score(PreferenceProfile $profile, Restaurant $restaurant): array
    {
        $dishes = $restaurant->menuItems;
        $affordable = $this->affordableDishes($profile, $dishes);
        $restaurantCategoryIds = $this->categoryIds($restaurant);
        $factors = [];

        $matchedCategoryIds = array_values(array_intersect($profile->categoryIds, $restaurantCategoryIds));
        $matchedInterestIds = array_values(array_filter(
            array_intersect($profile->interestCategoryIds, $restaurantCategoryIds),
            fn (int $id) => $profile->isInterest($id),
        ));
        $preferredCount = count($profile->categoryIds) ?: count($profile->interestCategoryIds);
        if ($preferredCount > 0) {
            $matches = count($matchedCategoryIds) + count($matchedInterestIds);
            $factors['category'] = min(1, $matches / min($preferredCount, self::CATEGORY_SATURATION));
        }

        if ($profile->hasBudget()) {
            $factors['budget'] = $dishes->isEmpty() ? 0.0 : $affordable->count() / $dishes->count();
        }

        $distance = null;
        if ($profile->hasLocation()) {
            $distance = $this->distanceKm($profile, $restaurant);
            $sameMunicipality = $profile->origin === null && $profile->prefersMunicipality($restaurant->municipality);
            $factors['location'] = $sameMunicipality ? 1.0 : max(0.0, 1 - $distance / self::DISTANCE_LIMIT_KM);
        }

        $matchedAttributes = [];
        if ($profile->foodAttributes !== []) {
            $offered = $affordable->flatMap(fn (MenuItem $dish) => $dish->food_attributes ?? [])->unique()->all();
            $matchedAttributes = array_values(array_intersect($profile->foodAttributes, $offered));
            $factors['attributes'] = count($matchedAttributes) / count($profile->foodAttributes);
        }

        $sharesHistory = false;
        if ($profile->learnedCategoryIds !== []) {
            $sharesHistory = array_intersect($profile->learnedCategoryIds, $restaurantCategoryIds) !== [];
            $factors['history'] = $sharesHistory ? 1.0 : 0.0;
        }

        return [
            'factors' => $factors,
            'match' => $this->match($factors),
            'rating_quality' => $this->ratingQuality($restaurant),
            'matched_category_ids' => $matchedCategoryIds,
            'matched_interest_ids' => $matchedInterestIds,
            'category_ids' => $restaurantCategoryIds,
            'affordable_count' => $affordable->count(),
            'available_count' => $dishes->count(),
            'distance_km' => $distance,
            'matched_attributes' => $matchedAttributes,
            'shares_history' => $sharesHistory,
        ];
    }

    /**
     * @param  float  $popularity  0–1, relative to the other candidates
     */
    public function rank(?int $match, float $ratingQuality, float $popularity): float
    {
        if ($match === null) {
            return round(0.67 * $ratingQuality + 0.33 * $popularity, 4);
        }

        return round(0.70 * ($match / 100) + 0.20 * $ratingQuality + 0.10 * $popularity, 4);
    }

    /**
     * Raw popularity signal; RecommendationEngine scales it against the other candidates.
     */
    public function popularitySignal(Restaurant $restaurant): float
    {
        return log(1 + (int) $restaurant->favorites_count + (int) $restaurant->recent_engagement);
    }

    /**
     * Dishes the budget allows (an interest category's dishes up to its price cap, see
     * PreferenceProfile::maxPriceFor()), best fit first: preferred category, then preferred
     * attributes, then most clicked recently, then cheapest.
     *
     * @param  Collection<int, MenuItem>  $dishes
     * @return Collection<int, MenuItem>
     */
    public function rankDishes(PreferenceProfile $profile, Collection $dishes): Collection
    {
        return $dishes
            ->filter(fn (MenuItem $dish) => $this->allowsPrice($profile, $dish))
            ->sortBy([
                fn (MenuItem $a, MenuItem $b) => $this->dishFit($profile, $b) <=> $this->dishFit($profile, $a),
                fn (MenuItem $a, MenuItem $b) => (int) $b->recent_clicks <=> (int) $a->recent_clicks,
                fn (MenuItem $a, MenuItem $b) => (float) $a->price <=> (float) $b->price,
            ])
            ->values();
    }

    /**
     * @param  Collection<int, MenuItem>  $dishes
     * @return Collection<int, MenuItem>
     */
    private function affordableDishes(PreferenceProfile $profile, Collection $dishes): Collection
    {
        return $profile->maxPrice === null
            ? $dishes
            : $dishes->filter(fn (MenuItem $dish) => (float) $dish->price <= $profile->maxPrice)->values();
    }

    /**
     * Whether a dish's price is within what the customer pays for its category.
     */
    public function allowsPrice(PreferenceProfile $profile, MenuItem $dish): bool
    {
        $cap = $profile->maxPriceFor($dish->food_category_id === null ? null : (int) $dish->food_category_id);

        return $cap === null || (float) $dish->price <= $cap;
    }

    private function dishFit(PreferenceProfile $profile, MenuItem $dish): int
    {
        $categoryFit = in_array((int) $dish->food_category_id, $profile->preferredCategoryIds(), true) ? 2 : 0;
        $attributeFit = count(array_intersect($profile->foodAttributes, $dish->food_attributes ?? []));

        return $categoryFit + $attributeFit;
    }

    /**
     * @return list<int>
     */
    private function categoryIds(Restaurant $restaurant): array
    {
        return $restaurant->categories->pluck('id')
            ->merge($restaurant->menuItems->pluck('food_category_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function distanceKm(PreferenceProfile $profile, Restaurant $restaurant): float
    {
        $from = $profile->origin ?? $profile->nearestMunicipality($restaurant)->townCenter();
        $to = $restaurant->hasMapPin()
            ? ['latitude' => $restaurant->latitude, 'longitude' => $restaurant->longitude]
            : $restaurant->municipality->townCenter();

        return round(Geo::distanceKm($from, $to), 1);
    }

    /**
     * @param  array<string, float>  $factors
     */
    private function match(array $factors): ?int
    {
        if ($factors === []) {
            return null;
        }

        $earned = 0.0;
        $possible = 0;
        foreach ($factors as $factor => $score) {
            $earned += self::WEIGHTS[$factor] * $score;
            $possible += self::WEIGHTS[$factor];
        }

        return (int) round(100 * $earned / $possible);
    }

    private function ratingQuality(Restaurant $restaurant): float
    {
        $count = (int) $restaurant->reviews_count;
        $sum = $count * (float) $restaurant->rating_average;
        $bayesian = (self::RATING_PRIOR_WEIGHT * self::RATING_PRIOR + $sum) / (self::RATING_PRIOR_WEIGHT + $count);

        return round(($bayesian - 1) / 4, 4);
    }
}
