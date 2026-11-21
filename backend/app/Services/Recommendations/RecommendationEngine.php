<?php

namespace App\Services\Recommendations;

use App\Models\Restaurant;
use App\Services\Recommendations\Hybrid\HybridRanker;
use App\Services\Recommendations\Hybrid\HybridScore;
use Illuminate\Support\Collection;

/**
 * Content-based restaurant and dish recommendations for customers.
 *
 *   load preferences → eligible restaurants → score → explain → rank → (caller records)
 *                                            ↳ DishRecommender: dishes across those restaurants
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
        private DishRecommender $dishes,
    ) {}

    /**
     * @param  array{municipality?: string|null, category_ids?: list<int>, search?: string|null, restaurant_ids?: list<int>}  $filters  hard filters for this request
     * @return Collection<int, Recommendation>
     */
    public function recommend(PreferenceProfile $profile, int $limit = 6, array $filters = []): Collection
    {
        return $this->feed($profile, $limit, 0, $filters)->restaurants;
    }

    /**
     * Ranked restaurants plus ranked individual dishes (see DishRecommender), both from
     * the same eligible restaurants, so the Discover page needs one candidate query.
     *
     * With a HybridRanker (Discover), the content-based order is adjusted by the customer's
     * learned interests and collaborative scores; without one (the chatbot) it is purely
     * content-based. Eligibility, budget and location rules apply the same either way.
     *
     * @param  array{municipality?: string|null, category_ids?: list<int>, search?: string|null, restaurant_ids?: list<int>}  $filters  hard filters for this request
     */
    public function feed(PreferenceProfile $profile, int $restaurantLimit, int $dishLimit, array $filters = [], ?HybridRanker $hybrid = null): RecommendationFeed
    {
        $candidates = $this->eligibility->candidates($profile, $filters);

        if ($candidates->isEmpty()) {
            return new RecommendationFeed(collect(), collect());
        }

        $popularity = $this->relativePopularity($candidates);

        // Score and rank every candidate; reasons and dishes don't affect the order, so
        // they are only worked out for the restaurants that make the list.
        $scored = $candidates
            ->map(function (Restaurant $restaurant) use ($profile, $popularity, $hybrid) {
                $score = $this->scorer->score($profile, $restaurant);
                $contentRank = $this->scorer->rank($score['match'], $score['rating_quality'], $popularity[$restaurant->id]);
                $personal = $hybrid?->restaurant($restaurant, $score['category_ids'], $contentRank);

                return [
                    'restaurant' => $restaurant,
                    'score' => $score,
                    'rank' => $personal->rank ?? $contentRank,
                    'personal' => $personal,
                ];
            })
            ->sortBy([
                fn (array $a, array $b) => $b['rank'] <=> $a['rank'],
                fn (array $a, array $b) => $a['restaurant']->name <=> $b['restaurant']->name,
            ])
            ->values();

        $ranked = $scored->take($restaurantLimit)->values();

        $this->eligibility->loadDishDetails($ranked->pluck('restaurant'));

        return new RecommendationFeed(
            restaurants: $this->present($profile, $ranked),
            dishes: $this->dishes->recommend($profile, $scored, $dishLimit, $hybrid),
        );
    }

    /**
     * @param  Collection<int, array{restaurant: Restaurant, score: array<string, mixed>, rank: float, personal: HybridScore|null}>  $ranked
     * @return Collection<int, Recommendation>
     */
    private function present(PreferenceProfile $profile, Collection $ranked): Collection
    {
        return $ranked->map(fn (array $entry) => new Recommendation(
            restaurant: $entry['restaurant'],
            match: $entry['score']['match'],
            rankScore: $entry['rank'],
            reasons: $this->explainer->withPersonalReasons($this->explainer->reasons($profile, $entry['restaurant'], $entry['score']), $entry['personal']),
            dishes: $this->scorer->rankDishes($profile, $entry['restaurant']->menuItems)->take(self::DISHES_PER_RESTAURANT)->values(),
            distanceKm: $entry['score']['distance_km'],
            personalization: $entry['personal'],
        ));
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
