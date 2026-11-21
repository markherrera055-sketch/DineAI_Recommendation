<?php

namespace App\Services\Recommendations;

use App\Models\RecommendationLog;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Step 6: store which recommendations were shown (restaurants and the dishes listed under
 * each), for the administrator's recommendation analytics. Clicks on them are recorded separately as `recommendation_click`
 * customer interactions.
 */
class RecommendationRecorder
{
    /**
     * @param  Collection<int, Recommendation>  $recommendations
     * @param  array<string, mixed>  $personalCriteria  HybridRanker::toLog() on Discover: kept under the `behavior`
     *                                                  and `collaborative` keys, which BehaviorReset removes
     */
    public function record(User $customer, string $context, PreferenceProfile $profile, Collection $recommendations, array $personalCriteria = []): RecommendationLog
    {
        $log = new RecommendationLog([
            'context' => $context,
            'criteria' => [...$profile->toLog(), ...Arr::only($personalCriteria, ['behavior', 'collaborative'])],
            'results' => $recommendations->map(fn (Recommendation $recommendation) => [
                'restaurant_id' => $recommendation->restaurant->id,
                'match' => $recommendation->match,
                'rank_score' => $recommendation->rankScore,
                // The dishes shown under the restaurant, for "most recommended dishes".
                'dish_ids' => $recommendation->dishes->pluck('id')->values()->all(),
            ])->all(),
            'results_count' => $recommendations->count(),
        ]);

        $log->user()->associate($customer)->save();

        return $log;
    }
}
