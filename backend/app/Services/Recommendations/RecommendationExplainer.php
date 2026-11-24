<?php

namespace App\Services\Recommendations;

use App\Enums\FoodAttribute;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Services\Recommendations\Hybrid\HybridScore;
use Illuminate\Support\Arr;

/**
 * Step 4: plain-language reasons for a recommendation, built only from the scorer's
 * findings and stored data. A reason is shown only when the factor actually helped.
 */
class RecommendationExplainer
{
    private const NEARBY_KM = 25;

    private const GOOD_RATING = 4.0;

    private const NOTABLE_FAVORITES = 3;

    private const NOTABLE_DISH_CLICKS = 3;

    /**
     * @param  array<string, mixed>  $score  RecommendationScorer::score() output
     * @return list<array{factor: string, text: string}>
     */
    public function reasons(PreferenceProfile $profile, Restaurant $restaurant, array $score): array
    {
        $reasons = [];

        if ($score['matched_category_ids'] !== []) {
            $names = array_values(Arr::only($profile->categoryNames, $score['matched_category_ids']));
            $reasons[] = ['factor' => 'category', 'text' => 'Serves '.self::list($names).' — your preferred '.(count($names) === 1 ? 'category' : 'categories')];
        }

        if (($score['matched_interest_ids'] ?? []) !== []) {
            $names = array_values(Arr::only($profile->categoryNames, $score['matched_interest_ids']));
            $reasons[] = ['factor' => 'interest', 'text' => 'Serves '.self::list($names).' — what you’ve been exploring lately'];
        }

        if ($profile->hasBudget() && $score['affordable_count'] > 0) {
            $reasons[] = ['factor' => 'budget', 'text' => $score['affordable_count'] === $score['available_count']
                ? "Every listed dish fits your {$profile->budgetLabel} budget"
                : "{$score['affordable_count']} of {$score['available_count']} dishes fit your {$profile->budgetLabel} budget"];
        }

        $location = $this->locationReason($profile, $restaurant, $score['distance_km']);
        if ($location !== null) {
            $reasons[] = ['factor' => 'location', 'text' => $location];
        }

        if ($score['matched_attributes'] !== []) {
            $labels = array_map(fn (array $attribute) => strtolower($attribute['label']), FoodAttribute::describe($score['matched_attributes']));
            $reasons[] = ['factor' => 'attributes', 'text' => 'Has '.self::list($labels).' dishes'];
        }

        if ($score['shares_history']) {
            $reasons[] = ['factor' => 'history', 'text' => 'Similar to restaurants you saved or rated highly'];
        }

        $reviews = (int) $restaurant->reviews_count;
        if ($reviews === 0) {
            $reasons[] = ['factor' => 'rating', 'text' => 'New on DineAI — not rated yet'];
        } elseif ((float) $restaurant->rating_average >= self::GOOD_RATING) {
            $average = number_format((float) $restaurant->rating_average, 1);
            $reasons[] = ['factor' => 'rating', 'text' => "Highly rated: {$average}★ from {$reviews} ".($reviews === 1 ? 'review' : 'reviews')];
        }

        if ((int) $restaurant->favorites_count >= self::NOTABLE_FAVORITES) {
            $reasons[] = ['factor' => 'popularity', 'text' => "Saved by {$restaurant->favorites_count} customers"];
        }

        return $reasons;
    }

    /**
     * Reasons for one recommended dish (see DishRecommender), most personal first.
     *
     * @param  array{category_match: bool, interest_match?: bool, matched_attributes: list<string>, shares_history: bool}  $fit
     * @param  array<string, mixed>  $restaurantScore  RecommendationScorer::score() output for the dish's restaurant
     * @return list<array{factor: string, text: string}>
     */
    public function dishReasons(PreferenceProfile $profile, Restaurant $restaurant, MenuItem $dish, array $fit, array $restaurantScore, int $recentClicks): array
    {
        $reasons = [];

        if ($fit['category_match']) {
            $name = $profile->categoryNames[(int) $dish->food_category_id] ?? $dish->category?->name;
            $reasons[] = ['factor' => 'category', 'text' => $name ? "{$name} — your preferred category" : 'In your preferred category'];
        }

        $interestName = null;
        if ($fit['interest_match'] ?? false) {
            $interestName = $profile->categoryNames[(int) $dish->food_category_id] ?? $dish->category?->name;
            $reasons[] = ['factor' => 'interest', 'text' => $interestName ? "{$interestName} — what you’ve been exploring lately" : 'Like the dishes you’ve been exploring lately'];
        }

        if ($fit['matched_attributes'] !== []) {
            $labels = array_map(fn (array $attribute) => strtolower($attribute['label']), FoodAttribute::describe($fit['matched_attributes']));
            $reasons[] = ['factor' => 'attributes', 'text' => ucfirst(self::list($labels)).', as you prefer'];
        }

        // "Above ₱500" has no price cap, so "fits your budget" would say nothing.
        if ($profile->hasBudget() && $profile->maxPrice !== null) {
            $reasons[] = ['factor' => 'budget', 'text' => (float) $dish->price > $profile->maxPrice
                ? 'Priced like the '.($interestName ?? 'dishes').' you’ve opened'
                : "Fits your {$profile->budgetLabel} budget"];
        }

        $location = $this->locationReason($profile, $restaurant, $restaurantScore['distance_km']);
        if ($location !== null) {
            $reasons[] = ['factor' => 'location', 'text' => $location];
        }

        if ($fit['shares_history'] && ! $fit['category_match'] && ! ($fit['interest_match'] ?? false)) {
            $reasons[] = ['factor' => 'history', 'text' => 'Like the restaurants you saved or rated highly'];
        }

        if ($recentClicks >= self::NOTABLE_DISH_CLICKS) {
            $reasons[] = ['factor' => 'popularity', 'text' => "Viewed {$recentClicks} times in the last 30 days"];
        }

        $reviews = (int) $restaurant->reviews_count;
        if ($reviews > 0 && (float) $restaurant->rating_average >= self::GOOD_RATING) {
            $average = number_format((float) $restaurant->rating_average, 1);
            $reasons[] = ['factor' => 'rating', 'text' => "From a {$average}★ restaurant"];
        }

        return $reasons;
    }

    /**
     * Adds the learned-interest and similar-customer reasons (when they helped, see
     * HybridRanker) right after the preferred-category reason, or first without one, so
     * cards that show only the top reasons still show what personalised the pick. The
     * learned-interest reason is left out when an interest-category reason already says it.
     *
     * @param  list<array{factor: string, text: string}>  $reasons
     * @return list<array{factor: string, text: string}>
     */
    public function withPersonalReasons(array $reasons, ?HybridScore $score): array
    {
        $personal = $score?->reasons() ?? [];
        if (in_array('interest', array_column($reasons, 'factor'), true)) {
            $personal = array_values(array_filter($personal, fn (array $reason) => $reason['factor'] !== 'learned'));
        }
        if ($personal === []) {
            return $reasons;
        }

        $at = ($reasons[0]['factor'] ?? null) === 'category' ? 1 : 0;
        array_splice($reasons, $at, 0, $personal);

        return $reasons;
    }

    /**
     * "In Bongabong, your preferred municipality", "About 8 km from your location", or null
     * when there is no location or the restaurant is too far for distance to be a selling point.
     */
    private function locationReason(PreferenceProfile $profile, Restaurant $restaurant, ?float $distanceKm): ?string
    {
        if ($distanceKm === null) {
            return null;
        }

        return match (true) {
            $profile->origin === null && $profile->prefersMunicipality($restaurant->municipality) => "In {$restaurant->municipality->label()}, ".(count($profile->municipalities) === 1 ? 'your preferred municipality' : 'one of your preferred municipalities'),
            $distanceKm > self::NEARBY_KM => null,
            $profile->origin !== null => self::km($distanceKm).' from your location',
            default => self::km($distanceKm)." from {$profile->nearestMunicipality($restaurant)->label()}",
        };
    }

    /**
     * "Seafood", "Seafood and Chicken", "Seafood, Chicken and Pork" (or "… or Pork").
     *
     * @param  list<string>  $items
     */
    public static function list(array $items, string $conjunction = 'and'): string
    {
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }

        return implode(', ', array_slice($items, 0, -1))." {$conjunction} ".end($items);
    }

    private static function km(float $distance): string
    {
        return $distance < 1 ? 'Less than 1 km' : 'About '.round($distance).' km';
    }
}
