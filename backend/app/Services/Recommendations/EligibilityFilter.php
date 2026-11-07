<?php

namespace App\Services\Recommendations;

use App\Enums\InteractionType;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Step 2: which restaurants may be recommended at all. These are hard rules; anything
 * that only makes a restaurant a better or worse fit belongs in RecommendationScorer.
 *
 * A restaurant is eligible when it is:
 *  - listed: active (not suspended or archived) and DineAI-managed or run by an approved owner;
 *  - in one of the seven 2nd District municipalities;
 *  - serving at least one available dish the customer can afford (price ≤ the budget's upper limit).
 *
 * Missing ratings never exclude a restaurant, so newly joined restaurants are eligible.
 * Optional request filters (e.g. the chatbot's "in Roxas") narrow the set further.
 */
class EligibilityFilter
{
    /**
     * Safety cap; the district has far fewer restaurants than this.
     */
    private const MAX_CANDIDATES = 500;

    private const ENGAGEMENT_DAYS = 30;

    /**
     * @param  array{municipality?: string|null, category_ids?: list<int>, search?: string|null, restaurant_ids?: list<int>}  $filters
     * @return Collection<int, Restaurant>
     */
    public function candidates(PreferenceProfile $profile, array $filters = []): Collection
    {
        $since = now()->subDays(self::ENGAGEMENT_DAYS);
        $maxPrice = $profile->maxPrice;

        return Restaurant::query()
            ->listed()
            ->inSecondDistrict()
            ->affordableWith($maxPrice)
            ->when($filters['municipality'] ?? null, fn (Builder $query, string $municipality) => $query->where('municipality', $municipality))
            ->when($filters['category_ids'] ?? [], fn (Builder $query, array $ids) => $query->where(fn (Builder $match) => $match
                ->whereHas('categories', fn (Builder $categories) => $categories->whereKey($ids))
                ->orWhereHas('menuItems', fn (Builder $items) => $items->available()->whereIn('food_category_id', $ids))))
            ->when($filters['search'] ?? null, fn (Builder $query, string $term) => $query->search($term))
            ->when($filters['restaurant_ids'] ?? null, fn (Builder $query, array $ids) => $query->whereKey($ids))
            ->with([
                'categories' => fn ($query) => $query->orderBy('food_categories.id'),
                'menuItems' => fn ($query) => $query
                    ->available()
                    ->with('category')
                    ->withCount(['interactions as recent_clicks' => fn (Builder $clicks) => $clicks
                        ->where('type', InteractionType::MenuItemClick)
                        ->where('created_at', '>=', $since)])
                    ->orderBy('price'),
            ])
            ->withCount([
                'visibleReviews as reviews_count',
                'favoritedBy as favorites_count',
                'interactions as recent_engagement' => fn (Builder $events) => $events
                    ->whereIn('type', InteractionType::engagement())
                    ->where('created_at', '>=', $since),
            ])
            ->withAvg('visibleReviews as rating_average', 'rating')
            ->orderBy('restaurants.id')
            ->limit(self::MAX_CANDIDATES)
            ->get();
    }
}
