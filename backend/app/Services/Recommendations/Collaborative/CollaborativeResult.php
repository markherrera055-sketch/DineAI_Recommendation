<?php

namespace App\Services\Recommendations\Collaborative;

/**
 * Raw output of the KNN model for one profile. Feature keys are "menu_item:{id}" and
 * "restaurant:{id}"; locations are municipality values.
 */
final readonly class CollaborativeResult
{
    /**
     * @param  list<array{0: int, 1: float}>  $neighbors  [model row, cosine similarity], most similar first
     * @param  array<string, float>  $userScores  user-based KNN: similarity-weighted mean of the neighbours' interest
     * @param  array<string, int>  $contributors  neighbours with interest in each feature
     * @param  array<string, float>  $itemScores  item-based KNN: Σ similarity × the customer's own interest
     * @param  array<string, float>  $locations  neighbours' municipality shares, similarity-weighted
     * @param  float  $coverage  share of the customer's (weighted) interest that the model knows (0–1)
     */
    public function __construct(
        public array $neighbors = [],
        public array $userScores = [],
        public array $contributors = [],
        public array $itemScores = [],
        public array $locations = [],
        public float $coverage = 0.0,
    ) {}

    public function isEmpty(): bool
    {
        return $this->userScores === [] && $this->itemScores === [];
    }

    /**
     * @return array{neighbors: list<array{0: int, 1: float}>, user: array<string, float>, contributors: array<string, int>, item: array<string, float>, locations: array<string, float>, coverage: float}
     */
    public function toArray(): array
    {
        return [
            'neighbors' => $this->neighbors,
            'user' => $this->userScores,
            'contributors' => $this->contributors,
            'item' => $this->itemScores,
            'locations' => $this->locations,
            'coverage' => $this->coverage,
        ];
    }
}
