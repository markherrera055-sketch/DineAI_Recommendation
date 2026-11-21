<?php

namespace App\Services\Recommendations\Hybrid;

use App\Services\Recommendations\Behavior\BehaviorProfile;
use App\Services\Recommendations\Collaborative\CollaborativeRecommendations;

/**
 * What DineAI knows about one customer beyond their saved preferences: their learned
 * interests (decayed behaviour scores) and collaborative (KNN) scores, if any. Both belong
 * to that customer alone and are never shown to anyone else.
 */
final readonly class PersonalSignals
{
    /**
     * @param  array<int, string>  $categoryNames  names of the learned food categories, keyed by id, for explanations
     */
    public function __construct(
        public BehaviorProfile $behavior,
        public CollaborativeRecommendations $collaborative,
        public array $categoryNames = [],
        public bool $learningPaused = false,
    ) {}

    /**
     * No learned interests and no collaborative scores: a new customer, or a request that
     * isn't personalised beyond saved preferences.
     */
    public static function none(string $collaborativeStatus = CollaborativeRecommendations::INSUFFICIENT_HISTORY): self
    {
        return new self(BehaviorProfile::empty(), CollaborativeRecommendations::unavailable($collaborativeStatus));
    }

    /**
     * The customer paused learning: nothing learned is used (their stored scores are kept,
     * just not read), so the ranking is content-based until they resume.
     */
    public static function paused(): self
    {
        return new self(
            BehaviorProfile::empty(),
            CollaborativeRecommendations::unavailable(CollaborativeRecommendations::LEARNING_PAUSED),
            learningPaused: true,
        );
    }
}
