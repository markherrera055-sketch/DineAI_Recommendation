<?php

namespace App\Services\Recommendations;

use App\Enums\InteractionType;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Services\Recommendations\Hybrid\HybridRanker;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Step 3b: individual dishes for the customer, picked from the eligible restaurants'
 * available dishes. Content-based, like RecommendationScorer, but per dish.
 *
 * Budget is a hard rule: only dishes priced ≤ the budget's upper limit are considered,
 * except that a dish in one of the customer's interest categories may cost up to the
 * price of the dishes they opened in it (PreferenceProfile::maxPriceFor()).
 * When the customer gave any food preference (categories, interest categories, dish
 * attributes, or categories learned from saved/highly rated restaurants), a dish must fit
 * at least one of them, so a nearby but unrelated dish is never presented as personalized.
 *
 * DISH MATCH is a weighted average over only the factors the customer gave, each 0–1:
 *
 *  | Factor     | Weight | Score                                                          |
 *  |------------|--------|----------------------------------------------------------------|
 *  | Category   | 45     | 1 when the dish is in a saved or interest food category        |
 *  | Attributes | 20     | share of the preferred dish attributes this dish has           |
 *  | Location   | 20     | the restaurant's location score (see RecommendationScorer)     |
 *  | History    | 15     | 1 when the dish's category is one the customer saved or rated  |
 *  |            |        | 4★+ restaurants for (only when such history exists)            |
 *
 *  match = round(100 × Σ(weight × score) ÷ Σ(weight of the factors given))
 *
 * RANK SCORE orders the list:
 *
 *  rank = 0.70 × match + 0.15 × restaurant rating quality + 0.15 × dish popularity
 *
 *  - rating quality is the restaurant's, as in RecommendationScorer (unrated = neutral).
 *  - popularity = ln(1 + the dish's menu clicks in the last 30 days) ÷ the highest value
 *    among the candidate dishes (0 when nobody has opened one yet).
 *
 * Without any preferences the match is null and rank = 0.5 × rating quality + 0.5 × popularity.
 * On Discover, a HybridRanker then adjusts that rank with the customer's learned interests and
 * collaborative scores (see HybridRanker); the match stays as above.
 *
 * DIVERSITY: at most PER_RESTAURANT dishes come from one restaurant, so one menu can't fill
 * the list, and at most `dineai.hybrid.dish_category_cap` from one food category while dishes
 * from other categories still fit. If the capped list is short, the best remaining dishes
 * fill it (still at most PER_RESTAURANT per restaurant), so a customer who only likes one
 * category still gets a full list.
 */
class DishRecommender
{
    public const WEIGHTS = [
        'category' => 45,
        'attributes' => 20,
        'location' => 20,
        'history' => 15,
    ];

    public const PER_RESTAURANT = 2;

    private const ENGAGEMENT_DAYS = 30;

    public function __construct(
        private RecommendationExplainer $explainer,
        private RecommendationClock $clock,
    ) {}

    /**
     * @param  Collection<int, array{restaurant: Restaurant, score: array<string, mixed>}>  $scoredRestaurants  every eligible restaurant with its RecommendationScorer::score()
     * @return Collection<int, DishRecommendation>
     */
    public function recommend(PreferenceProfile $profile, Collection $scoredRestaurants, int $limit, ?HybridRanker $hybrid = null): Collection
    {
        if ($limit < 1 || $scoredRestaurants->isEmpty()) {
            return collect();
        }

        $clicks = $this->recentClicks($scoredRestaurants->pluck('restaurant.id')->all());
        $highestPopularity = log(1 + max([0, ...array_values($clicks)]));
        $requiresFoodFit = $profile->preferredCategoryIds() !== [] || $profile->foodAttributes !== [] || $profile->learnedCategoryIds !== [];

        $entries = [];
        foreach ($scoredRestaurants as $scored) {
            $restaurant = $scored['restaurant'];

            foreach ($restaurant->menuItems as $dish) {
                $priceCap = $profile->maxPriceFor($dish->food_category_id === null ? null : (int) $dish->food_category_id);
                if ($priceCap !== null && (float) $dish->price > $priceCap) {
                    continue;
                }

                $fit = $this->fit($profile, $dish, $scored['score']);
                if ($requiresFoodFit && ! $fit['fits_food']) {
                    continue;
                }

                $dishClicks = $clicks[$dish->id] ?? 0;
                $popularity = $highestPopularity > 0 ? log(1 + $dishClicks) / $highestPopularity : 0.0;
                $contentRank = $this->rank($fit['match'], (float) $scored['score']['rating_quality'], $popularity);
                $personal = $hybrid?->dish($dish, $restaurant, $contentRank);

                $entries[] = [
                    'dish' => $dish,
                    'restaurant' => $restaurant,
                    'score' => $scored['score'],
                    'fit' => $fit,
                    'clicks' => $dishClicks,
                    'rank' => $personal->rank ?? $contentRank,
                    'personal' => $personal,
                ];
            }
        }

        $picked = $this->diversify(
            collect($entries)->sortBy([
                fn (array $a, array $b) => $b['rank'] <=> $a['rank'],
                fn (array $a, array $b) => (float) $a['dish']->price <=> (float) $b['dish']->price,
                fn (array $a, array $b) => $a['dish']->name <=> $b['dish']->name,
                fn (array $a, array $b) => $a['dish']->id <=> $b['dish']->id,
            ]),
            $limit,
        );

        (new EloquentCollection($picked->pluck('dish')->all()))->loadMissing('category');

        return $picked->map(fn (array $entry) => new DishRecommendation(
            dish: $entry['dish'],
            restaurant: $entry['restaurant'],
            match: $entry['fit']['match'],
            rankScore: $entry['rank'],
            reasons: $this->explainer->withPersonalReasons(
                $this->explainer->dishReasons($profile, $entry['restaurant'], $entry['dish'], $entry['fit'], $entry['score'], $entry['clicks']),
                $entry['personal'],
            ),
            distanceKm: $entry['score']['distance_km'],
            personalization: $entry['personal'],
        ))->values();
    }

    /**
     * @param  array<string, mixed>  $restaurantScore
     * @return array{match: int|null, category_match: bool, interest_match: bool, matched_attributes: list<string>, shares_history: bool, fits_food: bool}
     */
    private function fit(PreferenceProfile $profile, MenuItem $dish, array $restaurantScore): array
    {
        $categoryId = (int) $dish->food_category_id;
        $factors = [];

        $categoryMatch = in_array($categoryId, $profile->categoryIds, true);
        $interestMatch = $profile->isInterest($categoryId);
        if ($profile->preferredCategoryIds() !== []) {
            $factors['category'] = $categoryMatch || $interestMatch ? 1.0 : 0.0;
        }

        $matchedAttributes = array_values(array_intersect($profile->foodAttributes, $dish->food_attributes ?? []));
        if ($profile->foodAttributes !== []) {
            $factors['attributes'] = count($matchedAttributes) / count($profile->foodAttributes);
        }

        if (array_key_exists('location', $restaurantScore['factors'])) {
            $factors['location'] = (float) $restaurantScore['factors']['location'];
        }

        $sharesHistory = in_array($categoryId, $profile->learnedCategoryIds, true);
        if ($profile->learnedCategoryIds !== []) {
            $factors['history'] = $sharesHistory ? 1.0 : 0.0;
        }

        return [
            'match' => $this->match($factors),
            'category_match' => $categoryMatch,
            'interest_match' => $interestMatch,
            'matched_attributes' => $matchedAttributes,
            'shares_history' => $sharesHistory,
            'fits_food' => $categoryMatch || $interestMatch || $matchedAttributes !== [] || $sharesHistory,
        ];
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

    private function rank(?int $match, float $ratingQuality, float $popularity): float
    {
        if ($match === null) {
            return round(0.5 * $ratingQuality + 0.5 * $popularity, 4);
        }

        return round(0.70 * ($match / 100) + 0.15 * $ratingQuality + 0.15 * $popularity, 4);
    }

    /**
     * The best entries in order, with at most PER_RESTAURANT from any one restaurant and at
     * most the category cap from any one food category; then, if the list is still short,
     * the best skipped entries in order (the restaurant limit still applies).
     *
     * @param  Collection<int, array<string, mixed>>  $sorted
     * @return Collection<int, array<string, mixed>>
     */
    private function diversify(Collection $sorted, int $limit): Collection
    {
        $categoryCap = max(1, (int) config('dineai.hybrid.dish_category_cap', 3));
        $perRestaurant = [];
        $perCategory = [];
        $picked = [];
        $skipped = [];

        foreach ($sorted as $entry) {
            $restaurantId = $entry['restaurant']->id;
            if (($perRestaurant[$restaurantId] ?? 0) >= self::PER_RESTAURANT) {
                continue;
            }

            $categoryId = (int) $entry['dish']->food_category_id;
            if (($perCategory[$categoryId] ?? 0) >= $categoryCap) {
                $skipped[] = $entry;

                continue;
            }

            $perRestaurant[$restaurantId] = ($perRestaurant[$restaurantId] ?? 0) + 1;
            $perCategory[$categoryId] = ($perCategory[$categoryId] ?? 0) + 1;
            $picked[] = $entry;

            if (count($picked) === $limit) {
                return collect($picked);
            }
        }

        foreach ($skipped as $entry) {
            $restaurantId = $entry['restaurant']->id;
            if (($perRestaurant[$restaurantId] ?? 0) >= self::PER_RESTAURANT) {
                continue;
            }

            $perRestaurant[$restaurantId] = ($perRestaurant[$restaurantId] ?? 0) + 1;
            $picked[] = $entry;

            if (count($picked) === $limit) {
                break;
            }
        }

        return collect($picked);
    }

    /**
     * Menu clicks in the last 30 days per dish, for the given restaurants. One query.
     *
     * @param  list<int>  $restaurantIds
     * @return array<int, int>
     */
    private function recentClicks(array $restaurantIds): array
    {
        return $this->clock->before(DB::table('customer_interactions'))
            ->where('type', InteractionType::MenuItemClick)
            ->where('created_at', '>=', $this->clock->now()->subDays(self::ENGAGEMENT_DAYS))
            ->whereIn('restaurant_id', $restaurantIds)
            ->whereNotNull('menu_item_id')
            ->groupBy('menu_item_id')
            ->selectRaw('menu_item_id, count(*) as clicks')
            ->pluck('clicks', 'menu_item_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }
}
