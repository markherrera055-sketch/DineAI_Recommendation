<?php

namespace App\Services\Recommendations\Behavior;

use App\Models\CustomerInteraction;
use App\Models\RecommendationLog;
use App\Models\User;
use App\Models\UserBehaviorScore;
use Illuminate\Support\Facades\DB;

/**
 * "Forget what DineAI learned about me", in one transaction:
 *
 *  - deletes the customer's learned scores (user_behavior_scores);
 *  - unlinks their interactions (user_id → null): restaurant totals still count them;
 *  - unlinks their recommendation logs (user_id → null) and removes the learned/behavioural
 *    parts of each log's `criteria` (BEHAVIOR_CRITERIA_KEYS). What was shown (`results`,
 *    recommendation_log_items/_dishes) is kept, so impression counts and aggregate
 *    evaluation stay intact while nothing links them to the customer any more.
 *
 * Favorites, reviews and onboarding answers are the customer's own content, managed on
 * their own screens, and are not touched.
 */
class BehaviorReset
{
    /**
     * Criteria keys that describe learned behaviour rather than the request itself.
     */
    public const BEHAVIOR_CRITERIA_KEYS = ['learned_categories', 'interest_categories', 'interest_price_caps', 'behavior', 'collaborative'];

    private const CHUNK = 200;

    /**
     * @return array{scores_deleted: int, interactions_unlinked: int, recommendation_logs_unlinked: int}
     */
    public function reset(User $customer): array
    {
        return DB::transaction(function () use ($customer) {
            $scores = UserBehaviorScore::query()->where('user_id', $customer->id)->delete();
            $interactions = CustomerInteraction::query()->where('user_id', $customer->id)->update(['user_id' => null]);

            $logs = 0;
            RecommendationLog::query()
                ->where('user_id', $customer->id)
                ->select(['id', 'criteria'])
                ->chunkById(self::CHUNK, function ($chunk) use (&$logs) {
                    foreach ($chunk as $log) {
                        $criteria = is_array($log->criteria) ? $log->criteria : [];
                        foreach (self::BEHAVIOR_CRITERIA_KEYS as $key) {
                            unset($criteria[$key]);
                        }

                        RecommendationLog::query()->whereKey($log->id)->update([
                            'user_id' => null,
                            'criteria' => $criteria === [] ? null : json_encode($criteria),
                        ]);
                        $logs++;
                    }
                });

            return ['scores_deleted' => $scores, 'interactions_unlinked' => $interactions, 'recommendation_logs_unlinked' => $logs];
        });
    }
}
