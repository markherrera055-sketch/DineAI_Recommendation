<?php

namespace App\Services\Recommendations\Behavior;

use App\Enums\BehaviorDimension;
use App\Models\MenuItem;
use App\Services\Recommendations\Hybrid\HybridRanker;
use App\Services\Recommendations\PreferenceProfile;

/**
 * Customer preference analysis, implicit side: turns what the customer actually does
 * (their learned profile, see BehaviorSignals) into preferences Discover can match on,
 * next to what they told DineAI during onboarding.
 *
 * INTEREST CATEGORIES: the strongest learned food categories (the same order as "What
 * DineAI has learned") that are
 *  - at least `interest_min_strength` of the strongest learned category,
 *  - backed by at least `interest_min_events` category events, and
 *  - not already saved,
 * at most `interest_categories` of them. They count as preferred categories in the match
 * (RecommendationScorer, DishRecommender), so a customer whose activity has moved on to
 * new food sees it on Discover instead of only their onboarding answers.
 *
 * INTEREST PRICE CAPS: the saved budget is per dish, but some food is bought by the group
 * (a bilao, a package). For an interest category, dishes may cost up to the highest price
 * of a dish the customer opened in that category (and still has learned interest in);
 * every other dish keeps the saved budget's limit.
 *
 * Nothing implicit is used when learning is paused or the learned weight is switched off
 * (HybridRanker::$learnedWeight = 0), so those settings mean exactly what they say.
 */
class ImplicitPreferences
{
    public function apply(PreferenceProfile $profile, HybridRanker $hybrid): PreferenceProfile
    {
        if ($hybrid->learnedWeight <= 0) {
            return $profile;
        }

        $interests = $this->interestCategories($profile, $hybrid->signals->behavior);
        if ($interests === []) {
            return $profile;
        }

        return $profile->with([
            'interestCategoryIds' => $interests,
            'interestPriceCaps' => $this->priceCaps($profile, $hybrid->signals->behavior, $interests),
        ]);
    }

    /**
     * @return list<int>
     */
    public function interestCategories(PreferenceProfile $profile, BehaviorProfile $behavior): array
    {
        $config = (array) config('dineai.hybrid', []);

        if (($behavior->events[BehaviorDimension::Category->value] ?? 0) < (int) ($config['interest_min_events'] ?? 5)) {
            return [];
        }

        $limit = max(0, (int) ($config['interest_categories'] ?? 3));
        $minStrength = (float) ($config['interest_min_strength'] ?? 0.5);
        $interests = [];

        foreach (array_keys($behavior->scores(BehaviorDimension::Category)) as $key) {
            if (count($interests) >= $limit || $behavior->strength(BehaviorDimension::Category, $key) < $minStrength) {
                break;
            }
            if (! in_array((int) $key, $profile->categoryIds, true)) {
                $interests[] = (int) $key;
            }
        }

        return $interests;
    }

    /**
     * @param  list<int>  $interests
     * @return array<int, float>
     */
    private function priceCaps(PreferenceProfile $profile, BehaviorProfile $behavior, array $interests): array
    {
        $opened = array_keys(array_filter($behavior->scores(BehaviorDimension::MenuItem), fn (float $score) => $score > 0));

        if ($profile->maxPrice === null || $opened === []) {
            return [];
        }

        return MenuItem::query()
            ->whereKey(array_map('intval', $opened))
            ->whereIn('food_category_id', $interests)
            ->toBase()
            ->groupBy('food_category_id')
            ->selectRaw('food_category_id, max(price) as highest')
            ->pluck('highest', 'food_category_id')
            ->map(fn ($price) => (float) $price)
            ->filter(fn (float $price) => $price > $profile->maxPrice)
            ->mapWithKeys(fn (float $price, $categoryId) => [(int) $categoryId => $price])
            ->all();
    }
}
