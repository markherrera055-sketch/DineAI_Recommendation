<?php

namespace App\Services\Recommendations\Collaborative;

use App\Enums\BehaviorDimension;

/**
 * Collaborative scores for one customer, or the reason there are none. When unavailable,
 * every score is 0 and the recommendation engine stays content-based.
 */
final readonly class CollaborativeRecommendations
{
    public const AVAILABLE = 'available';

    public const DISABLED = 'disabled';

    public const NO_MODEL = 'no_model';

    public const MODEL_UNAVAILABLE = 'model_unavailable';

    public const KEY_MISMATCH = 'pseudonym_key_mismatch';

    public const INSUFFICIENT_HISTORY = 'insufficient_history';

    public const NO_OVERLAP = 'no_overlap';

    /** The customer paused learning, so their history isn't used for collaborative scores. */
    public const LEARNING_PAUSED = 'learning_paused';

    /** @var array{user: float, item: float} highest user/item score, for hybridScore() */
    private array $highest;

    /**
     * @param  array{user: float, item: float}  $blend  the model's user/item mix (KnnModel::blend())
     */
    public function __construct(
        public string $status,
        public ?string $release = null,
        public ?CollaborativeResult $result = null,
        public float $confidence = 0.0,
        public int $events = 0,
        public int $minExplanationNeighbors = 3,
        public array $blend = ['user' => 0.5, 'item' => 0.5],
    ) {
        $this->highest = [
            'user' => max([0.0, ...array_values($result?->userScores ?? [])]),
            'item' => max([0.0, ...array_values($result?->itemScores ?? [])]),
        ];
    }

    public static function unavailable(string $status, int $events = 0, ?string $release = null): self
    {
        return new self($status, $release, events: $events);
    }

    public function isAvailable(): bool
    {
        return $this->status === self::AVAILABLE && $this->result !== null;
    }

    public function userScore(BehaviorDimension $dimension, int|string $key): float
    {
        return $this->result?->userScores[$dimension->value.':'.$key] ?? 0.0;
    }

    public function itemScore(BehaviorDimension $dimension, int|string $key): float
    {
        return $this->result?->itemScores[$dimension->value.':'.$key] ?? 0.0;
    }

    /**
     * The collaborative score used for ranking, 0–1: user-based and item-based scores, each
     * scaled against the customer's highest, mixed by the model's blend. This is the
     * "hybrid" that dineai-ml's evaluation measured against the popularity baseline
     * (recommender/evaluate.py `score_methods`).
     */
    public function hybridScore(BehaviorDimension $dimension, int|string $key): float
    {
        if (! $this->isAvailable()) {
            return 0.0;
        }

        $user = $this->highest['user'] > 0 ? $this->userScore($dimension, $key) / $this->highest['user'] : 0.0;
        $item = $this->highest['item'] > 0 ? $this->itemScore($dimension, $key) / $this->highest['item'] : 0.0;

        return max(0.0, min(1.0, $this->blend['user'] * $user + $this->blend['item'] * $item));
    }

    public function locationScore(string $municipality): float
    {
        return $this->result?->locations[$municipality] ?? 0.0;
    }

    /**
     * Whether enough similar customers back this dish/restaurant to say so. No identity is
     * ever revealed, only that several customers with similar tastes liked it.
     */
    public function canExplainSimilarCustomers(BehaviorDimension $dimension, int|string $key): bool
    {
        return ($this->result?->contributors[$dimension->value.':'.$key] ?? 0) >= $this->minExplanationNeighbors;
    }

    public function neighborCount(): int
    {
        return count($this->result?->neighbors ?? []);
    }
}
