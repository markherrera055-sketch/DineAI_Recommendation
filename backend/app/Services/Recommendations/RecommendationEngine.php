<?php

namespace App\Services\Recommendations;

use App\Models\Restaurant;
use Illuminate\Support\Collection;

/**
 * Content-based restaurant and dish recommendations for customers.
 *
 *   load preferences → eligible restaurants → score → explain → rank → (caller records)
 *
 * Used by the Discover feed and the chatbot, so both always agree. Each step lives in its
 * own class: PreferenceRetriever, EligibilityFilter, RecommendationScorer,
 * RecommendationExplainer; RecommendationRecorder stores what was shown.
 */
class RecommendationEngine
{
    public const DISHES_PER_RESTAURANT = 3;

    public function __construct(
        private EligibilityFilter $eligibility,
        private RecommendationScorer $scorer,
        private RecommendationExplainer $explainer,
    ) {}

    /**
     * @param  array{municipality?: string|null, category_ids?: list<int>, search?: string|null, restaurant_ids?: list<int>}  $filters  hard filters for this request
     * @return Collection<int, Recommendation>
     */
    public function recommend(PreferenceProfile $profile, int $limit = 6, array $filters = []): Collection
    {
        $candidates = $this->eligibility->candidates($profile, $filters);

        if ($candidates->isEmpty()) {
            return collect();
        }

        $popularity = $this->relativePopularity($candidates);

        return $candidates
            ->map(function (Restaurant $restaurant) use ($profile, $popularity) {
                $score = $this->scorer->score($profile, $restaurant);

                return new Recommendation(
                    restaurant: $restaurant,
                    match: $score['match'],
                    rankScore: $this->scorer->rank($score['match'], $score['rating_quality'], $popularity[$restaurant->id]),
                    reasons: $this->explainer->reasons($profile, $restaurant, $score),
                    dishes: $this->scorer->rankDishes($profile, $restaurant->menuItems)->take(self::DISHES_PER_RESTAURANT)->values(),
                    distanceKm: $score['distance_km'],
                );
            })
            ->sortBy([
                fn (Recommendation $a, Recommendation $b) => $b->rankScore <=> $a->rankScore,
                fn (Recommendation $a, Recommendation $b) => $a->restaurant->name <=> $b->restaurant->name,
            ])
            ->take($limit)
            ->values();
    }

    /**
     * Popularity scaled 0–1 against the most popular candidate.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, Restaurant>  $candidates
     * @return array<int, float>
     */
    private function relativePopularity($candidates): array
    {
        $signals = $candidates->mapWithKeys(fn (Restaurant $restaurant) => [$restaurant->id => $this->scorer->popularitySignal($restaurant)]);
        $highest = $signals->max();

        return $signals->map(fn (float $signal) => $highest > 0 ? $signal / $highest : 0.0)->all();
    }
}
