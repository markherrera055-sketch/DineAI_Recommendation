<?php

namespace App\Services\Recommendations\Hybrid;

use App\Enums\BehaviorDimension;
use App\Models\MenuItem;
use App\Models\Restaurant;

/**
 * Blends Discover's content-based rank with the customer's learned interests and
 * collaborative (KNN) scores. It only reorders: eligibility, budget and location rules are
 * applied before it, and the "% match" stays the content-based preference match.
 *
 *  rank = (1 − wL − wC) × content rank + wL × learned + wC × collaborative
 *
 * WEIGHTS shrink with confidence, so a weak signal can't take over:
 *  - wL = learned_weight × min(1, learned events ÷ learned_confidence_events)
 *  - wC = collaborative_weight × KNN confidence (CollaborativeRecommender: history × coverage),
 *    and 0 when that confidence is below min_collaborative_confidence or no valid model is active
 *  - learned_weight is capped at 0.20 (LEARNED_MAX_WEIGHT) and collaborative_weight at 0.5;
 *    wL + wC is capped at 0.5, so the content-based rank always keeps at least half of the
 *    weight. Either signal is switched off by setting its weight to 0.
 *  - while the customer has paused learning, both weights are 0 (PersonalSignalsResolver
 *    doesn't load learned or collaborative data then either)
 *
 * LEARNED fit (0–1, each part relative to the customer's strongest interest of that kind):
 *  - restaurant: 0.6 × strongest learned category among its categories + 0.4 × the restaurant itself
 *  - dish: 0.5 × its food category + 0.3 × the dish itself + 0.2 × its restaurant
 *
 * COLLABORATIVE score (0–1): CollaborativeRecommendations::hybridScore() for the restaurant or dish.
 *
 * With nothing learned and no collaborative scores (a new customer) both weights are 0 and
 * the content-based rank is returned unchanged.
 *
 * Reasons are only given when a signal really moved the rank (score ≥ explain_threshold and
 * weight ≥ min_explained_weight). "Similar customers" additionally needs at least
 * `knn.min_explanation_neighbors` similar customers behind the item, and never says who or
 * how many.
 */
final class HybridRanker
{
    public const STRATEGY_CONTENT = 'content_based';

    public const STRATEGY_LEARNED = 'content_with_learned_interests';

    public const STRATEGY_HYBRID = 'hybrid_collaborative';

    private const MAX_WEIGHT = 0.5;

    /** Learned interests never get more than 20% of the rank. */
    public const LEARNED_MAX_WEIGHT = 0.2;

    public readonly float $learnedWeight;

    public readonly float $collaborativeWeight;

    public readonly float $learnedConfidence;

    private float $explainThreshold;

    private float $minExplainedWeight;

    /**
     * @param  array<string, mixed>|null  $config  defaults to config('dineai.hybrid')
     */
    public function __construct(public readonly PersonalSignals $signals, ?array $config = null)
    {
        $config ??= (array) config('dineai.hybrid', []);

        $events = $signals->behavior->isEmpty() ? 0 : $signals->behavior->eventCount();
        $this->learnedConfidence = min(1.0, $events / max(1, (int) ($config['learned_confidence_events'] ?? 15)));
        $learned = self::clampWeight($config['learned_weight'] ?? 0.2, self::LEARNED_MAX_WEIGHT) * $this->learnedConfidence;

        $collaborative = 0.0;
        $knn = $signals->collaborative;
        if ($knn->isAvailable() && $knn->confidence >= (float) ($config['min_collaborative_confidence'] ?? 0.2)) {
            $collaborative = self::clampWeight($config['collaborative_weight'] ?? 0.25, self::MAX_WEIGHT) * min(1.0, $knn->confidence);
        }

        if ($signals->learningPaused) {
            $learned = 0.0;
            $collaborative = 0.0;
        }

        if ($learned + $collaborative > self::MAX_WEIGHT) {
            $scale = self::MAX_WEIGHT / ($learned + $collaborative);
            $learned *= $scale;
            $collaborative *= $scale;
        }

        $this->learnedWeight = round($learned, 6);
        $this->collaborativeWeight = round($collaborative, 6);
        $this->explainThreshold = (float) ($config['explain_threshold'] ?? 0.5);
        $this->minExplainedWeight = (float) ($config['min_explained_weight'] ?? 0.03);
    }

    public static function for(PersonalSignals $signals): self
    {
        return new self($signals);
    }

    public function isActive(): bool
    {
        return $this->learnedWeight > 0 || $this->collaborativeWeight > 0;
    }

    public function strategy(): string
    {
        return match (true) {
            $this->collaborativeWeight > 0 => self::STRATEGY_HYBRID,
            $this->learnedWeight > 0 => self::STRATEGY_LEARNED,
            default => self::STRATEGY_CONTENT,
        };
    }

    /**
     * @param  list<int>  $categoryIds  the restaurant's categories (its tags and its dishes' categories)
     */
    public function restaurant(Restaurant $restaurant, array $categoryIds, float $contentRank): HybridScore
    {
        if (! $this->isActive()) {
            return HybridScore::contentOnly($contentRank);
        }

        $behavior = $this->signals->behavior;
        [$categoryId, $categoryStrength] = $this->strongestCategory($categoryIds);
        $restaurantStrength = $behavior->strength(BehaviorDimension::Restaurant, $restaurant->id);
        $learned = 0.6 * $categoryStrength + 0.4 * $restaurantStrength;
        $collaborative = $this->signals->collaborative->hybridScore(BehaviorDimension::Restaurant, $restaurant->id);

        return new HybridScore(
            rank: $this->blend($contentRank, $learned, $collaborative),
            contentRank: $contentRank,
            learned: round($learned, 4),
            collaborative: round($collaborative, 4),
            learnedReason: $this->explainsLearned($learned) ? $this->learnedText($categoryId, $categoryStrength, 'places') : null,
            collaborativeReason: $this->explainsCollaborative($collaborative, BehaviorDimension::Restaurant, $restaurant->id)
                ? 'Liked by customers with tastes similar to yours'
                : null,
        );
    }

    public function dish(MenuItem $dish, Restaurant $restaurant, float $contentRank): HybridScore
    {
        if (! $this->isActive()) {
            return HybridScore::contentOnly($contentRank);
        }

        $behavior = $this->signals->behavior;
        $categoryId = (int) $dish->food_category_id;
        $categoryStrength = $behavior->strength(BehaviorDimension::Category, $categoryId);
        $learned = 0.5 * $categoryStrength
            + 0.3 * $behavior->strength(BehaviorDimension::MenuItem, $dish->id)
            + 0.2 * $behavior->strength(BehaviorDimension::Restaurant, $restaurant->id);
        $collaborative = $this->signals->collaborative->hybridScore(BehaviorDimension::MenuItem, $dish->id);

        return new HybridScore(
            rank: $this->blend($contentRank, $learned, $collaborative),
            contentRank: $contentRank,
            learned: round($learned, 4),
            collaborative: round($collaborative, 4),
            learnedReason: $this->explainsLearned($learned) ? $this->learnedText($categoryId, $categoryStrength, 'dishes') : null,
            collaborativeReason: $this->explainsCollaborative($collaborative, BehaviorDimension::MenuItem, $dish->id)
                ? 'Enjoyed by customers with tastes similar to yours'
                : null,
        );
    }

    /**
     * What the customer may see about how their feed was personalised. Booleans only:
     * no scores, no model details, nothing about other customers.
     *
     * @return array{strategy: string, learned_interests_used: bool, collaborative_used: bool, learning_paused: bool}
     */
    public function summary(): array
    {
        return [
            'strategy' => $this->strategy(),
            'learned_interests_used' => $this->learnedWeight > 0,
            'collaborative_used' => $this->collaborativeWeight > 0,
            'learning_paused' => $this->signals->learningPaused,
        ];
    }

    /**
     * Stored with the recommendation log under the `behavior` and `collaborative` criteria
     * keys, which BehaviorReset removes when the customer resets what was learned.
     *
     * @return array{behavior: array<string, mixed>, collaborative: array<string, mixed>}
     */
    public function toLog(): array
    {
        $knn = $this->signals->collaborative;

        return [
            'behavior' => [
                'weight' => $this->learnedWeight,
                'confidence' => round($this->learnedConfidence, 4),
                'paused' => $this->signals->learningPaused,
            ],
            'collaborative' => [
                'status' => $knn->status,
                'release' => $knn->release,
                'confidence' => round($knn->confidence, 4),
                'weight' => $this->collaborativeWeight,
            ],
        ];
    }

    private function blend(float $contentRank, float $learned, float $collaborative): float
    {
        $content = 1 - $this->learnedWeight - $this->collaborativeWeight;

        return round($content * $contentRank + $this->learnedWeight * $learned + $this->collaborativeWeight * $collaborative, 4);
    }

    /**
     * @param  list<int>  $categoryIds
     * @return array{0: int|null, 1: float} [category id, strength]
     */
    private function strongestCategory(array $categoryIds): array
    {
        $best = [null, 0.0];
        foreach ($categoryIds as $categoryId) {
            $strength = $this->signals->behavior->strength(BehaviorDimension::Category, $categoryId);
            if ($strength > $best[1] || ($strength === $best[1] && $best[0] !== null && $categoryId < $best[0])) {
                $best = [(int) $categoryId, $strength];
            }
        }

        return $best;
    }

    private function explainsLearned(float $learned): bool
    {
        return $this->learnedWeight >= $this->minExplainedWeight && $learned >= $this->explainThreshold;
    }

    private function explainsCollaborative(float $collaborative, BehaviorDimension $dimension, int $key): bool
    {
        return $this->collaborativeWeight >= $this->minExplainedWeight
            && $collaborative >= $this->explainThreshold
            && $this->signals->collaborative->canExplainSimilarCustomers($dimension, $key);
    }

    private function learnedText(?int $categoryId, float $categoryStrength, string $noun): string
    {
        $name = $categoryId === null ? null : ($this->signals->categoryNames[$categoryId] ?? null);

        return $name !== null && $categoryStrength >= $this->explainThreshold
            ? "Matches your recent interest in {$name}"
            : "Like the {$noun} you’ve been exploring lately";
    }

    private static function clampWeight(mixed $weight, float $max): float
    {
        return max(0.0, min($max, (float) $weight));
    }
}
