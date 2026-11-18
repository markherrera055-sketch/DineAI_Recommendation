<?php

namespace App\Services\Recommendations;

use App\Enums\FoodAttribute;
use App\Models\Restaurant;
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

        if ($profile->hasBudget() && $score['affordable_count'] > 0) {
            $reasons[] = ['factor' => 'budget', 'text' => $score['affordable_count'] === $score['available_count']
                ? "Every listed dish fits your {$profile->budgetLabel} budget"
                : "{$score['affordable_count']} of {$score['available_count']} dishes fit your {$profile->budgetLabel} budget"];
        }

        if ($score['distance_km'] !== null) {
            $reason = match (true) {
                $profile->origin === null && $profile->municipality === $restaurant->municipality => "In {$restaurant->municipality->label()}, your preferred municipality",
                $score['distance_km'] > self::NEARBY_KM => null,
                $profile->origin !== null => self::km($score['distance_km']).' from your location',
                default => self::km($score['distance_km'])." from {$profile->municipality->label()}",
            };

            if ($reason !== null) {
                $reasons[] = ['factor' => 'location', 'text' => $reason];
            }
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
     * "Seafood", "Seafood and Chicken", "Seafood, Chicken and Pork".
     *
     * @param  list<string>  $items
     */
    public static function list(array $items): string
    {
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }

        return implode(', ', array_slice($items, 0, -1)).' and '.end($items);
    }

    private static function km(float $distance): string
    {
        return $distance < 1 ? 'Less than 1 km' : 'About '.round($distance).' km';
    }
}
