<?php

namespace App\Services\Recommendations;

use App\Models\RecommendationLog;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Step 6: store which recommendations were shown, for the administrator's recommendation
 * activity statistics. Clicks on them are recorded separately as `recommendation_click`
 * customer interactions.
 */
class RecommendationRecorder
{
    /**
     * @param  Collection<int, Recommendation>  $recommendations
     */
    public function record(User $customer, string $context, PreferenceProfile $profile, Collection $recommendations): RecommendationLog
    {
        $log = new RecommendationLog([
            'context' => $context,
            'criteria' => $profile->toLog(),
            'results' => $recommendations->map(fn (Recommendation $recommendation) => [
                'restaurant_id' => $recommendation->restaurant->id,
                'match' => $recommendation->match,
                'rank_score' => $recommendation->rankScore,
            ])->all(),
            'results_count' => $recommendations->count(),
        ]);

        $log->user()->associate($customer)->save();

        return $log;
    }
}
