<?php

namespace App\Services\Recommendations;

use App\Enums\InteractionType;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Step 2: which restaurants may be recommended at all. These are hard rules; anything
 * that only makes a restaurant a better or worse fit belongs in RecommendationScorer.
 *
 * A restaurant is eligible when it is:
 *  - listed: active (not suspended or archived) and DineAI-managed or run by an approved owner;
 *  - in one of the seven 2nd District municipalities;
 *  - serving at least one available dish the customer can afford (price ≤ the budget's upper
 *    limit, or for an interest category ≤ its price cap, see PreferenceProfile::maxPriceFor()).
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

    public function __construct(private RecommendationClock $clock) {}

    /**
     * @param  array{municipality?: string|null, category_ids?: list<int>, search?: string|null, restaurant_ids?: list<int>}  $filters
     * @return Collection<int, Restaurant>
     */
    public function candidates(PreferenceProfile $profile, array $filters = []): Collection
    {
        $since = $this->clock->now()->subDays(self::ENGAGEMENT_DAYS);
        $maxPrice = $profile->maxPrice;

        // Ratings, favorites and recent engagement are aggregated once per table and joined,
        // rather than counted with a subquery per restaurant. The 30-day engagement window
        // then uses the (type, created_at) index instead of reading every past interaction.
        $reviews = $this->clock->before(DB::table('reviews'))
            ->whereNull('hidden_at')
            ->groupBy('restaurant_id')
            ->selectRaw('restaurant_id, count(*) as reviews_count, avg(rating) as rating_average');
        $favorites = $this->clock->before(DB::table('favorites'))
            ->groupBy('restaurant_id')
            ->selectRaw('restaurant_id, count(*) as favorites_count');
        $engagement = $this->clock->before(DB::table('customer_interactions'))
            ->whereIn('type', InteractionType::engagement())
            ->where('created_at', '>=', $since)
            ->whereNotNull('restaurant_id')
            ->groupBy('restaurant_id')
            ->selectRaw('restaurant_id, count(*) as recent_engagement');

        return Restaurant::query()
            ->select('restaurants.*')
            ->selectRaw('coalesce(review_totals.reviews_count, 0) as reviews_count, review_totals.rating_average, coalesce(favorite_totals.favorites_count, 0) as favorites_count, coalesce(engagement_totals.recent_engagement, 0) as recent_engagement')
            ->leftJoinSub($reviews, 'review_totals', 'review_totals.restaurant_id', '=', 'restaurants.id')
            ->leftJoinSub($favorites, 'favorite_totals', 'favorite_totals.restaurant_id', '=', 'restaurants.id')
            ->leftJoinSub($engagement, 'engagement_totals', 'engagement_totals.restaurant_id', '=', 'restaurants.id')
            ->listed()
            ->inSecondDistrict()
            ->where(fn (Builder $affordable) => $affordable
                ->affordableWith($maxPrice)
                ->when($maxPrice !== null, function (Builder $query) use ($profile) {
                    foreach ($profile->interestPriceCaps as $categoryId => $cap) {
                        $query->orWhereHas('menuItems', fn (Builder $items) => $items
                            ->available()
                            ->where('food_category_id', $categoryId)
                            ->where('price', '<=', $cap));
                    }
                }))
            ->when($filters['municipality'] ?? null, fn (Builder $query, string $municipality) => $query->where('municipality', $municipality))
            ->when($filters['category_ids'] ?? [], fn (Builder $query, array $ids) => $query->where(fn (Builder $match) => $match
                ->whereHas('categories', fn (Builder $categories) => $categories->whereKey($ids))
                ->orWhereHas('menuItems', fn (Builder $items) => $items->available()->whereIn('food_category_id', $ids))))
            ->when($filters['search'] ?? null, fn (Builder $query, string $term) => $query->search($term))
            ->when($filters['restaurant_ids'] ?? null, fn (Builder $query, array $ids) => $query->whereKey($ids))
            ->with([
                'categories' => fn ($query) => $query->orderBy('food_categories.id'),
                // Dish categories and click counts are loaded later, only for the restaurants
                // that make the final list (see loadDishDetails()).
                // Only the columns scoring, the chatbot and RecommendationResource read.
                'menuItems' => fn ($query) => $query
                    ->available()
                    ->select(['id', 'restaurant_id', 'food_category_id', 'name', 'price', 'is_available', 'food_attributes', 'image_path'])
                    ->orderBy('price'),
            ])
            ->orderBy('restaurants.id')
            ->limit(self::MAX_CANDIDATES)
            ->get();
    }

    /**
     * Load what dish ranking and display need (each dish's category and its clicks in the
     * last 30 days) for the given restaurants' already-loaded menu items. Two queries,
     * however many restaurants.
     *
     * @param  iterable<Restaurant>  $restaurants
     */
    public function loadDishDetails(iterable $restaurants): void
    {
        $dishes = new Collection(collect($restaurants)->flatMap(fn (Restaurant $restaurant) => $restaurant->menuItems)->all());

        if ($dishes->isEmpty()) {
            return;
        }

        $since = $this->clock->now()->subDays(self::ENGAGEMENT_DAYS);

        $dishes->load('category')->loadCount(['interactions as recent_clicks' => fn (Builder $clicks) => $this->clock->before($clicks
            ->where('type', InteractionType::MenuItemClick)
            ->where('created_at', '>=', $since), 'customer_interactions.created_at')]);
    }
}
