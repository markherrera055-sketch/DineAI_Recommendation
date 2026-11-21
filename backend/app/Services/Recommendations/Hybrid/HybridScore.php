<?php

namespace App\Services\Recommendations\Hybrid;

/**
 * How learned interests and collaborative scores adjusted one restaurant's or dish's
 * content-based rank (see HybridRanker).
 */
final readonly class HybridScore
{
    /**
     * @param  float  $rank  final 0–1 rank used for ordering
     * @param  float  $contentRank  the content-based rank it started from
     * @param  float  $learned  0–1 fit with the customer's learned interests
     * @param  float  $collaborative  0–1 collaborative (KNN) score
     * @param  string|null  $learnedReason  plain-language reason when learned interests helped enough to say so
     * @param  string|null  $collaborativeReason  plain-language reason when similar customers helped enough to say so
     */
    public function __construct(
        public float $rank,
        public float $contentRank,
        public float $learned = 0.0,
        public float $collaborative = 0.0,
        public ?string $learnedReason = null,
        public ?string $collaborativeReason = null,
    ) {}

    /**
     * Unchanged content-based rank (no personal signals).
     */
    public static function contentOnly(float $contentRank): self
    {
        return new self($contentRank, $contentRank);
    }

    /**
     * @return list<array{factor: string, text: string}>
     */
    public function reasons(): array
    {
        return array_values(array_filter([
            $this->learnedReason === null ? null : ['factor' => 'learned', 'text' => $this->learnedReason],
            $this->collaborativeReason === null ? null : ['factor' => 'similar_customers', 'text' => $this->collaborativeReason],
        ]));
    }
}
