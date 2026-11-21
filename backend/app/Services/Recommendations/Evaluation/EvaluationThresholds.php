<?php

namespace App\Services\Recommendations\Evaluation;

/**
 * Readiness requirements, the same defaults as dineai-ml/recommender/evaluate.py Thresholds.
 * They are not configurable for real data: below them no numbers are reported.
 * min_test_users also applies to each reported group (e.g. cold-start customers).
 */
final readonly class EvaluationThresholds
{
    public function __construct(
        public int $minUserEvents = 5,
        public int $minActiveUsers = 20,
        public int $minItems = 10,
        public int $minTestUsers = 10,
    ) {}

    /**
     * @return array{min_user_events: int, min_active_users: int, min_items: int, min_test_users: int}
     */
    public function toArray(): array
    {
        return [
            'min_user_events' => $this->minUserEvents,
            'min_active_users' => $this->minActiveUsers,
            'min_items' => $this->minItems,
            'min_test_users' => $this->minTestUsers,
        ];
    }
}
