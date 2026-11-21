<?php

namespace App\Services\Analytics;

use App\Enums\BudgetRange;
use App\Enums\InteractionType;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\Review;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Performance and customer-preference insights for one restaurant, shown only to its
 * owner. Customer data is aggregated: no individual customer is identified.
 */
class RestaurantInsights
{
    private const TOP = 5;

    public function __construct(private PlatformAnalytics $platform) {}

    /**
     * @return array<string, mixed>
     */
    public function dashboard(Restaurant $restaurant): array
    {
        $since = now()->subDays(29)->startOfDay();
        $engagement = $restaurant->interactions()
            ->where('created_at', '>=', $since)
            ->whereIn('type', InteractionType::engagement())
            ->toBase()
            ->selectRaw('type, count(*) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $menu = $restaurant->menuItems()->toBase()
            ->selectRaw('count(*) as total, coalesce(sum(case when is_available = 1 then 1 else 0 end), 0) as available')
            ->first();
        $favorites = DB::table('favorites')->where('restaurant_id', $restaurant->id)
            ->selectRaw('count(*) as total, coalesce(sum(case when created_at >= ? then 1 else 0 end), 0) as recent', [$since])
            ->first();

        return [
            'menu' => [
                'total' => (int) $menu->total,
                'available' => (int) $menu->available,
                'unavailable' => (int) $menu->total - (int) $menu->available,
            ],
            'rating' => $restaurant->ratingSummary(),
            'reviews_total' => $restaurant->reviews()->count(),
            'favorites' => [
                'total' => (int) $favorites->total,
                'last_30_days' => (int) $favorites->recent,
            ],
            'engagement_30d' => collect(InteractionType::engagement())
                ->mapWithKeys(fn (InteractionType $type) => [$type->value.'s' => (int) ($engagement[$type->value] ?? 0)])
                ->all(),
            'recommended_30d' => $this->timesRecommended($restaurant, $since),
            'popular_menu_items' => $this->popularMenuItems($restaurant, $since),
            'recent_reviews' => $restaurant->visibleReviews()->with('user')->latest()->latest('id')->limit(3)->get()->map(fn (Review $review) => [
                'id' => $review->id,
                'rating' => $review->rating,
                'comment' => $review->comment,
                'reviewer' => $review->user->name,
                'created_at' => $review->created_at?->toIso8601String(),
            ])->all(),
            'preference_insights' => $this->localDemand($restaurant, self::TOP),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function insights(Restaurant $restaurant): array
    {
        $prices = $restaurant->menuItems()->available()->pluck('price')->map(fn ($price) => (float) $price);

        return [
            'local_category_demand' => $this->localDemand($restaurant),
            'local_budget_preferences' => $this->budgetFit($restaurant, $prices->all()),
            'audience_categories' => $this->audienceCategories($restaurant),
            'rating_trend' => $this->ratingTrend($restaurant),
            'favorites_trend' => $this->favoritesTrend($restaurant),
            'price_range' => $prices->isEmpty() ? null : ['min' => $prices->min(), 'max' => $prices->max()],
        ];
    }

    /**
     * How many times the restaurant appeared in a recommendation list.
     */
    private function timesRecommended(Restaurant $restaurant, CarbonInterface $since): int
    {
        return DB::table('recommendation_log_items')
            ->where('restaurant_id', $restaurant->id)
            ->where('created_at', '>=', $since)
            ->count();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function popularMenuItems(Restaurant $restaurant, CarbonInterface $since): array
    {
        $clicks = fn (Builder $events) => $events->where('type', InteractionType::MenuItemClick)->where('created_at', '>=', $since);

        return $restaurant->menuItems()
            ->whereHas('interactions', $clicks)
            ->withCount(['interactions as clicks' => $clicks])
            ->orderByDesc('clicks')
            ->orderBy('name')
            ->limit(self::TOP)
            ->get()
            ->map(fn (MenuItem $item) => ['id' => $item->id, 'name' => $item->name, 'price' => (float) $item->price, 'clicks' => (int) $item->clicks])
            ->all();
    }

    /**
     * Food categories chosen by customers who prefer this restaurant's municipality,
     * marked with whether the restaurant serves them.
     *
     * @return array<string, mixed>
     */
    private function localDemand(Restaurant $restaurant, ?int $limit = null): array
    {
        $served = $restaurant->categories()->pluck('food_categories.id')
            ->merge($restaurant->menuItems()->available()->whereNotNull('food_category_id')->pluck('food_category_id'))
            ->unique()
            ->all();

        $categories = collect($this->platform->categoryPreferences($restaurant->municipality))
            ->filter(fn (array $category) => $category['value'] > 0)
            ->map(fn (array $category) => [...$category, 'served' => in_array($category['id'], $served, true)])
            ->values();

        return [
            'municipality_label' => $restaurant->municipality->label(),
            'customers' => DB::table('user_preferences')->where('is_completed', true)->where('preferred_location', $restaurant->municipality->value)->count(),
            'categories' => ($limit ? $categories->take($limit) : $categories)->all(),
        ];
    }

    /**
     * Budget ranges of local customers, with how many of the restaurant's dishes each can afford.
     *
     * @param  list<float>  $prices
     * @return list<array<string, mixed>>
     */
    private function budgetFit(Restaurant $restaurant, array $prices): array
    {
        return collect($this->platform->budgetPreferences($restaurant->municipality))
            ->map(function (array $budget) use ($prices) {
                $max = BudgetRange::from($budget['value'])->maxPrice();

                return [
                    ...$budget,
                    'affordable_dishes' => collect($prices)->filter(fn (float $price) => $max === null || $price <= $max)->count(),
                    'total_dishes' => count($prices),
                ];
            })
            ->all();
    }

    /**
     * Preferred categories of customers who viewed, saved or reviewed this restaurant.
     *
     * @return array{customers: int, categories: list<array{id: int, name: string, value: int}>}
     */
    private function audienceCategories(Restaurant $restaurant): array
    {
        $customerIds = DB::table('customer_interactions')->where('restaurant_id', $restaurant->id)->whereIn('type', InteractionType::dashboard())->whereNotNull('user_id')->select('user_id')
            ->union(DB::table('favorites')->where('restaurant_id', $restaurant->id)->select('user_id'))
            ->union(DB::table('reviews')->where('restaurant_id', $restaurant->id)->select('user_id'));

        $customers = DB::query()->fromSub($customerIds, 'audience')->count();

        // Joined as a derived table (the UNION already removes duplicates): MySQL runs
        // `whereIn(<union>)` as a dependent subquery per preference row, which is slow.
        $categories = DB::table('user_preferred_categories')
            ->join('user_preferences', 'user_preferences.id', '=', 'user_preferred_categories.user_preference_id')
            ->joinSub($customerIds, 'audience', 'audience.user_id', '=', 'user_preferences.user_id')
            ->join('food_categories', 'food_categories.id', '=', 'user_preferred_categories.food_category_id')
            ->selectRaw('food_categories.id, food_categories.name, count(*) as total')
            ->groupBy('food_categories.id', 'food_categories.name')
            ->orderByDesc('total')
            ->orderBy('food_categories.name')
            ->limit(8)
            ->get()
            ->map(fn ($row) => ['id' => (int) $row->id, 'name' => $row->name, 'value' => (int) $row->total])
            ->all();

        return ['customers' => $customers, 'categories' => $categories];
    }

    /**
     * Average visible rating per month for the last six months.
     *
     * @return list<array{month: string, label: string, average: float|null, count: int}>
     */
    private function ratingTrend(Restaurant $restaurant): array
    {
        $from = now()->startOfMonth()->subMonths(5);
        $reviews = $restaurant->visibleReviews()->where('created_at', '>=', $from)->get(['rating', 'created_at'])
            ->groupBy(fn (Review $review) => $review->created_at->format('Y-m'));

        return collect(range(0, 5))->map(function (int $offset) use ($from, $reviews) {
            $month = $from->copy()->addMonths($offset);
            $inMonth = $reviews->get($month->format('Y-m'), collect());

            return [
                'month' => $month->format('Y-m'),
                'label' => $month->format('M Y'),
                'average' => $inMonth->isEmpty() ? null : round($inMonth->avg('rating'), 1),
                'count' => $inMonth->count(),
            ];
        })->all();
    }

    /**
     * New favorites per week for the last eight weeks.
     *
     * @return list<array{week_start: string, count: int}>
     */
    private function favoritesTrend(Restaurant $restaurant): array
    {
        $from = now()->startOfWeek()->subWeeks(7);
        $dates = DB::table('favorites')->where('restaurant_id', $restaurant->id)->where('created_at', '>=', $from)->pluck('created_at');

        return collect(range(0, 7))->map(function (int $offset) use ($from, $dates) {
            $start = $from->copy()->addWeeks($offset);
            $end = $start->copy()->addWeek();

            return [
                'week_start' => $start->toDateString(),
                'count' => $dates->filter(fn ($date) => $date >= $start->toDateTimeString() && $date < $end->toDateTimeString())->count(),
            ];
        })->all();
    }
}
