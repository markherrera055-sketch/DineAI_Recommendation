<?php

namespace App\Services\Analytics;

use App\Enums\InteractionType;
use App\Enums\Municipality;
use App\Enums\UserRole;
use App\Models\CustomerInteraction;
use App\Models\MenuItem;
use App\Models\RecommendationLog;
use App\Models\Restaurant;
use App\Models\Review;
use App\Models\User;
use App\Models\UserPreference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The administrator's analytics dashboard. Every figure is an aggregate over stored
 * records, scoped by {@see AnalyticsFilters}; nothing is estimated or generated.
 *
 * How the filters apply:
 * - Date range: anything with a timestamp (registrations, interactions, reviews,
 *   favorites, recommendation lists). Current-state data (restaurant locations,
 *   customer preferences) isn't limited by date.
 * - Municipality: restaurants by location; their dishes, reviews, interactions and
 *   recommendations through the restaurant; customers by their preferred location.
 * - Food category: restaurants tagged with it or serving a dish in it; dishes by their
 *   own category; customers who chose it during personalization.
 */
class DashboardAnalytics
{
    private const TOP_DISHES = 10;

    /** @var array{lists: int, lists_with_dishes: int, entries: int, restaurants: array<int, int>, dishes: array<int, int>, contexts: array<string, int>}|null */
    private ?array $recommendationTally = null;

    /** @var list<int>|null */
    private ?array $filteredRestaurantIds = null;

    public function __construct(private readonly AnalyticsFilters $filters) {}

    /**
     * Headline totals as of the range's end, with how many were added in the range and
     * the change against the previous period of the same length.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $reviews = $this->windowCounts($this->reviews());
        $reviews['average_rating'] = $this->averageRating($this->reviews()->where('reviews.created_at', '<=', $this->filters->end()));

        return [
            'customers' => $this->windowCounts($this->customers()),
            'restaurants' => $this->windowCounts($this->restaurants()),
            'menu_items' => $this->windowCounts($this->menuItems()),
            'recommendations' => $this->recommendationWindows(),
            'reviews' => $reviews,
            'interactions' => $this->windowCounts($this->interactions()),
        ];
    }

    /**
     * New customer accounts per time bucket.
     *
     * @return array<string, mixed>
     */
    public function registrations(): array
    {
        $byDay = $this->countByDay($this->customers(), 'users.created_at');
        [$previousStart, $previousEnd] = $this->filters->previousPeriod();

        return [
            'series' => $this->series(['customers' => $byDay]),
            'total' => (int) $byDay->sum(),
            'previous_total' => $this->customers()->where('users.created_at', '>=', $previousStart)->where('users.created_at', '<', $previousEnd)->count(),
        ];
    }

    /**
     * Restaurants per 2nd District municipality, next to how many customers prefer eating
     * there. The municipality filter is shown as a highlight rather than applied, since
     * filtering to one municipality would leave one bar.
     *
     * @return array<string, mixed>
     */
    public function restaurantDistribution(): array
    {
        $restaurants = $this->restaurantQuery(withMunicipality: false)
            ->toBase()
            ->selectRaw("municipality, count(*) as total, sum(case when status = 'active' then 1 else 0 end) as active")
            ->groupBy('municipality')
            ->get()
            ->keyBy('municipality');

        $demand = UserPreference::query()
            ->where('is_completed', true)
            ->when($this->filters->category, fn (Builder $query, $category) => $query->whereHas('categories', fn (Builder $categories) => $categories->whereKey($category->id)))
            ->toBase()
            ->selectRaw('preferred_location, count(*) as total')
            ->groupBy('preferred_location')
            ->pluck('total', 'preferred_location');

        $rows = array_map(fn (Municipality $municipality) => [
            'municipality' => $municipality->value,
            'label' => $municipality->label(),
            'restaurants' => (int) ($restaurants[$municipality->value]->total ?? 0),
            'active_restaurants' => (int) ($restaurants[$municipality->value]->active ?? 0),
            'customers_preferring' => (int) ($demand[$municipality->value] ?? 0),
        ], Municipality::secondDistrict());

        return [
            'municipalities' => $rows,
            'total_restaurants' => array_sum(array_column($rows, 'restaurants')),
            // Customers who chose "anywhere" (no preferred municipality).
            'customers_without_location' => (int) ($demand[''] ?? 0),
            'highlight' => $this->filters->municipality?->value,
        ];
    }

    /**
     * How many customers chose each food category during personalization.
     *
     * @return array<string, mixed>
     */
    public function foodPreferences(PlatformAnalytics $platform): array
    {
        $customers = UserPreference::query()
            ->where('is_completed', true)
            ->when($this->filters->municipality, fn (Builder $query, Municipality $place) => $query->where('preferred_location', $place))
            ->count();

        return [
            'categories' => array_map(fn (array $category) => [
                ...$category,
                'share' => $customers > 0 ? round($category['value'] / $customers * 100, 1) : 0,
            ], $platform->categoryPreferences($this->filters->municipality)),
            'customers_with_preferences' => $customers,
            'highlight' => $this->filters->category?->id,
        ];
    }

    /**
     * Customers' usual spending per meal, chosen during personalization.
     *
     * @return array<string, mixed>
     */
    public function budgets(PlatformAnalytics $platform): array
    {
        $ranges = $platform->budgetPreferences($this->filters->municipality, $this->filters->category);
        $total = array_sum(array_column($ranges, 'customers'));
        $most = collect($ranges)->sortByDesc('customers')->first();

        return [
            'ranges' => array_map(fn (array $range) => [...$range, 'share' => $total > 0 ? round($range['customers'] / $total * 100, 1) : 0], $ranges),
            'total' => $total,
            'most_common' => $total > 0 ? $most['label'] : null,
        ];
    }

    /**
     * The dishes recommended most often, the dishes customers opened most often, and how
     * recommendations performed in the range.
     *
     * @return array<string, mixed>
     */
    public function recommendations(): array
    {
        $tally = $this->tallyRecommendations();
        $clicks = $this->interactions()->where('type', InteractionType::RecommendationClick)->whereBetween('created_at', $this->range())->count();
        $menuClicks = $this->interactions()
            ->where('type', InteractionType::MenuItemClick)
            ->whereNotNull('menu_item_id')
            ->whereBetween('created_at', $this->range())
            ->toBase()
            ->selectRaw('menu_item_id, count(*) as total')
            ->groupBy('menu_item_id')
            ->pluck('total', 'menu_item_id')
            ->all();

        return [
            'recommended_dishes' => $this->rankDishes($tally['dishes']),
            'clicked_dishes' => $this->rankDishes($menuClicks),
            'stats' => [
                'lists_generated' => $tally['lists'],
                'lists_with_dish_data' => $tally['lists_with_dishes'],
                'restaurants_shown' => $tally['entries'],
                'clicks' => $clicks,
                'click_through_rate' => $tally['entries'] > 0 ? round($clicks / $tally['entries'] * 100, 1) : null,
                'by_context' => [
                    ['context' => RecommendationLog::CONTEXT_DISCOVER, 'label' => 'Discover feed', 'shown' => $tally['contexts'][RecommendationLog::CONTEXT_DISCOVER] ?? 0],
                    ['context' => RecommendationLog::CONTEXT_CHATBOT, 'label' => 'Chatbot', 'shown' => $tally['contexts'][RecommendationLog::CONTEXT_CHATBOT] ?? 0],
                ],
            ],
        ];
    }

    /**
     * Customer interactions per time bucket, one series per interaction type.
     *
     * @return array<string, mixed>
     */
    public function engagement(): array
    {
        $expression = AnalyticsFilters::localDateSql('created_at');
        $rows = $this->interactions()
            ->whereBetween('created_at', $this->range())
            ->toBase()
            ->selectRaw("{$expression} as day, type, count(*) as total")
            ->groupByRaw("{$expression}, type")
            ->get();

        [$previousStart, $previousEnd] = $this->filters->previousPeriod();
        $previous = $this->interactions()
            ->where('created_at', '>=', $previousStart)
            ->where('created_at', '<', $previousEnd)
            ->toBase()
            ->selectRaw('type, count(*) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $byType = collect(InteractionType::dashboard())->mapWithKeys(fn (InteractionType $type) => [
            $type->value => $rows->where('type', $type->value)->pluck('total', 'day')->map(fn ($total) => (int) $total),
        ])->all();

        return [
            'types' => array_map(fn (InteractionType $type) => [
                'key' => $type->value,
                'label' => $type->label(),
                'total' => (int) $byType[$type->value]->sum(),
                'previous_total' => (int) ($previous[$type->value] ?? 0),
            ], InteractionType::dashboard()),
            'series' => $this->series($byType),
            'total' => (int) $rows->sum('total'),
            // Searches aren't tied to a restaurant, so a municipality or category filter leaves them out.
            'searches_excluded' => $this->filters->hasRestaurantFilter(),
            'top_searches' => $this->filters->hasRestaurantFilter() ? [] : $this->topSearches(),
        ];
    }

    /**
     * Rating average, 1–5 star distribution and review trend for visible reviews.
     *
     * @return array<string, mixed>
     */
    public function ratings(): array
    {
        $inRange = fn () => $this->reviews()->whereBetween('reviews.created_at', $this->range());
        $distribution = $inRange()->toBase()->selectRaw('rating, count(*) as total')->groupBy('rating')->pluck('total', 'rating');
        $count = (int) $distribution->sum();

        [$previousStart, $previousEnd] = $this->filters->previousPeriod();
        $previous = $this->reviews()->where('reviews.created_at', '>=', $previousStart)->where('reviews.created_at', '<', $previousEnd);

        $expression = AnalyticsFilters::localDateSql('reviews.created_at');
        $daily = $inRange()->toBase()
            ->selectRaw("{$expression} as day, count(*) as total, sum(rating) as rating_sum")
            ->groupByRaw($expression)
            ->get();

        $trend = collect($this->filters->buckets())->map(fn (array $bucket) => [...$bucket, 'reviews' => 0, 'rating_sum' => 0])->keyBy('key')->all();
        foreach ($daily as $row) {
            $key = $this->filters->bucketKey($row->day);
            if (isset($trend[$key])) {
                $trend[$key]['reviews'] += (int) $row->total;
                $trend[$key]['rating_sum'] += (int) $row->rating_sum;
            }
        }

        return [
            'average' => $count > 0 ? round($distribution->map(fn ($total, $rating) => $rating * $total)->sum() / $count, 2) : null,
            'count' => $count,
            'previous_average' => $this->averageRating(clone $previous),
            'previous_count' => (clone $previous)->count(),
            'overall_average' => $this->averageRating($this->reviews()),
            'overall_count' => $this->reviews()->count(),
            'distribution' => array_map(fn (int $rating) => ['rating' => $rating, 'reviews' => (int) ($distribution[$rating] ?? 0)], [5, 4, 3, 2, 1]),
            'trend' => array_values(array_map(fn (array $bucket) => [
                'key' => $bucket['key'],
                'start' => $bucket['start'],
                'end' => $bucket['end'],
                'reviews' => $bucket['reviews'],
                'average' => $bucket['reviews'] > 0 ? round($bucket['rating_sum'] / $bucket['reviews'], 2) : null,
            ], $trend)),
        ];
    }

    /**
     * Restaurants ranked by engagement (or another column), with their rating, reviews,
     * favorites and recommendation appearances in the range. Paginated.
     *
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function topRestaurants(string $sort, string $direction, int $page, int $perPage): array
    {
        $range = $this->range();
        $appearances = $this->tallyRecommendations()['restaurants'];

        $rows = $this->restaurants()
            ->with('owner:id,status')
            ->withCount([
                'interactions as engagement' => fn (Builder $query) => $query->whereIn('type', InteractionType::dashboard())->whereBetween('created_at', $range),
                'visibleReviews as reviews_count' => fn (Builder $query) => $query->whereBetween('reviews.created_at', $range),
                'favoritedBy as favorites_count' => fn (Builder $query) => $query->whereBetween('favorites.created_at', $range),
            ])
            ->withAvg(['visibleReviews as rating_average' => fn (Builder $query) => $query->whereBetween('reviews.created_at', $range)], 'rating')
            ->get()
            ->map(fn (Restaurant $restaurant) => [
                'id' => $restaurant->id,
                'name' => $restaurant->name,
                'municipality_label' => $restaurant->municipality->label(),
                'is_listed' => $restaurant->isListed(),
                'engagement' => (int) $restaurant->engagement,
                'rating' => $restaurant->rating_average === null ? null : round((float) $restaurant->rating_average, 1),
                'reviews' => (int) $restaurant->reviews_count,
                'favorites' => (int) $restaurant->favorites_count,
                'recommendations' => $appearances[$restaurant->id] ?? 0,
            ]);

        // Missing ratings always sort last; ties fall back to name.
        $sorted = $rows->sort(function (array $a, array $b) use ($sort, $direction) {
            if ($sort === 'name') {
                return $direction === 'asc' ? strcasecmp($a['name'], $b['name']) : strcasecmp($b['name'], $a['name']);
            }
            if ($a[$sort] === null || $b[$sort] === null) {
                return ($a[$sort] === null) <=> ($b[$sort] === null) ?: strcasecmp($a['name'], $b['name']);
            }

            return ($direction === 'asc' ? $a[$sort] <=> $b[$sort] : $b[$sort] <=> $a[$sort]) ?: strcasecmp($a['name'], $b['name']);
        })->values();

        $total = $sorted->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);

        return [
            'data' => $sorted->slice(($page - 1) * $perPage, $perPage)
                ->values()
                ->map(fn (array $row, int $index) => ['rank' => ($page - 1) * $perPage + $index + 1, ...$row])
                ->all(),
            'meta' => ['current_page' => $page, 'last_page' => $lastPage, 'per_page' => $perPage, 'total' => $total],
        ];
    }

    // ---------------------------------------------------------------------------------
    // Filtered base queries
    // ---------------------------------------------------------------------------------

    /**
     * @return Builder<User>
     */
    private function customers(): Builder
    {
        return User::query()
            ->withRole(UserRole::Customer)
            ->when($this->filters->municipality, fn (Builder $query, Municipality $place) => $query->whereHas('preference', fn (Builder $preference) => $preference->where('preferred_location', $place)))
            ->when($this->filters->category, fn (Builder $query, $category) => $query->whereHas('preference.categories', fn (Builder $categories) => $categories->whereKey($category->id)));
    }

    /**
     * Restaurants that aren't archived.
     *
     * @return Builder<Restaurant>
     */
    private function restaurants(): Builder
    {
        return $this->restaurantQuery();
    }

    /**
     * @return Builder<Restaurant>
     */
    private function restaurantQuery(bool $withMunicipality = true, bool $withTrashed = false): Builder
    {
        $category = $this->filters->category;

        return Restaurant::query()
            ->when($withTrashed, fn (Builder $query) => $query->withTrashed())
            ->when($withMunicipality && $this->filters->municipality, fn (Builder $query) => $query->where('restaurants.municipality', $this->filters->municipality))
            ->when($category, fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->whereHas('categories', fn (Builder $categories) => $categories->whereKey($category->id))
                ->orWhereHas('menuItems', fn (Builder $items) => $items->where('food_category_id', $category->id))));
    }

    /**
     * Dishes on menus (not archived). The category filter matches the dish's own category.
     *
     * @return Builder<MenuItem>
     */
    private function menuItems(): Builder
    {
        return MenuItem::query()
            ->when($this->filters->municipality, fn (Builder $query, Municipality $place) => $query->whereHas('restaurant', fn (Builder $restaurant) => $restaurant->withTrashed()->where('municipality', $place)))
            ->when($this->filters->category, fn (Builder $query, $category) => $query->where('food_category_id', $category->id));
    }

    /**
     * @return Builder<CustomerInteraction>
     */
    private function interactions(): Builder
    {
        return CustomerInteraction::query()->whereIn('type', InteractionType::dashboard())->when(
            $this->filters->hasRestaurantFilter(),
            fn (Builder $query) => $query->whereIn('restaurant_id', $this->filteredRestaurantIds()),
        );
    }

    /**
     * Visible reviews (hidden ones were moderated out).
     *
     * @return Builder<Review>
     */
    private function reviews(): Builder
    {
        return Review::query()->visible()->when(
            $this->filters->hasRestaurantFilter(),
            fn (Builder $query) => $query->whereIn('reviews.restaurant_id', $this->filteredRestaurantIds()),
        );
    }

    // ---------------------------------------------------------------------------------
    // Aggregation helpers
    // ---------------------------------------------------------------------------------

    /**
     * Total as of the range's end, added in the range, added in the previous period, and
     * the percentage change between the two. One query.
     *
     * @param  Builder<covariant Model>  $query
     * @return array{total: int, current: int, previous: int, change: float|null}
     */
    private function windowCounts(Builder $query): array
    {
        $column = $query->qualifyColumn('created_at');
        [$previousStart, $previousEnd] = $this->filters->previousPeriod();

        $row = $query->toBase()
            ->selectRaw(
                "count(*) as total, sum(case when {$column} >= ? then 1 else 0 end) as current, sum(case when {$column} >= ? and {$column} < ? then 1 else 0 end) as previous",
                [$this->filters->start(), $previousStart, $previousEnd],
            )
            ->where($column, '<=', $this->filters->end())
            ->first();

        return $this->withChange((int) $row->total, (int) $row->current, (int) $row->previous);
    }

    /**
     * @return array{total: int, current: int, previous: int, change: float|null}
     */
    private function withChange(int $total, int $current, int $previous): array
    {
        return [
            'total' => $total,
            'current' => $current,
            'previous' => $previous,
            'change' => $previous > 0 ? round(($current - $previous) / $previous * 100, 1) : null,
        ];
    }

    /**
     * @param  Builder<covariant Model>  $query
     */
    private function averageRating(Builder $query): ?float
    {
        $average = $query->avg('rating');

        return $average === null ? null : round((float) $average, 2);
    }

    /**
     * Rows per local day within the range.
     *
     * @param  Builder<covariant Model>  $query
     * @return Collection<string, int>
     */
    private function countByDay(Builder $query, string $column): Collection
    {
        $expression = AnalyticsFilters::localDateSql($column);

        return $query->whereBetween($column, $this->range())
            ->toBase()
            ->selectRaw("{$expression} as day, count(*) as total")
            ->groupByRaw($expression)
            ->pluck('total', 'day')
            ->map(fn ($total) => (int) $total);
    }

    /**
     * Roll per-day counts up into the range's buckets, one value per named series.
     *
     * @param  array<string, Collection<string, int>>  $dailyBySeries
     * @return list<array<string, mixed>>
     */
    private function series(array $dailyBySeries): array
    {
        $buckets = collect($this->filters->buckets())
            ->map(fn (array $bucket) => [...$bucket, ...array_fill_keys(array_keys($dailyBySeries), 0)])
            ->keyBy('key')
            ->all();

        foreach ($dailyBySeries as $name => $daily) {
            foreach ($daily as $day => $total) {
                $key = $this->filters->bucketKey((string) $day);
                if (isset($buckets[$key])) {
                    $buckets[$key][$name] += $total;
                }
            }
        }

        return array_values($buckets);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function range(): array
    {
        return [$this->filters->start(), $this->filters->end()];
    }

    /**
     * @return list<array{query: string, value: int}>
     */
    private function topSearches(): array
    {
        return CustomerInteraction::query()
            ->where('type', InteractionType::Search)
            ->whereBetween('created_at', $this->range())
            ->whereNotNull('search_query')
            ->toBase()
            ->selectRaw('search_query, count(*) as total')
            ->groupBy('search_query')
            ->orderByDesc('total')
            ->orderBy('search_query')
            ->limit(5)
            ->get()
            ->map(fn ($row) => ['query' => $row->search_query, 'value' => (int) $row->total])
            ->all();
    }

    /**
     * Load the dishes behind `[menu_item_id => count]`, apply the dish filters, and rank them.
     *
     * @param  array<int, int>  $counts
     * @return list<array<string, mixed>>
     */
    private function rankDishes(array $counts): array
    {
        if ($counts === []) {
            return [];
        }

        return MenuItem::withTrashed()
            ->with(['restaurant' => fn ($query) => $query->withTrashed(), 'category'])
            ->whereKey(array_keys($counts))
            ->when($this->filters->municipality, fn (Builder $query, Municipality $place) => $query->whereHas('restaurant', fn (Builder $restaurant) => $restaurant->withTrashed()->where('municipality', $place)))
            ->when($this->filters->category, fn (Builder $query, $category) => $query->where('food_category_id', $category->id))
            ->get()
            ->map(fn (MenuItem $item) => [
                'id' => $item->id,
                'name' => $item->name,
                'restaurant' => $item->restaurant?->name,
                'category' => $item->category?->name,
                'price' => (float) $item->price,
                'value' => (int) $counts[$item->id],
            ])
            ->sortBy([['value', 'desc'], ['name', 'asc']])
            ->take(self::TOP_DISHES)
            ->values()
            ->all();
    }

    // ---------------------------------------------------------------------------------
    // Recommendation logs
    //
    // Each log's results are also stored one row per restaurant shown
    // (`recommendation_log_items`) and per dish shown (`recommendation_log_dishes`), so
    // appearances are counted with indexed SQL instead of decoding every log's JSON.
    // ---------------------------------------------------------------------------------

    /**
     * Recommendation entries in the range: per restaurant, per dish, and per screen.
     * Memoized, since the recommendations and ranking sections both use it.
     *
     * @return array{lists: int, lists_with_dishes: int, entries: int, restaurants: array<int, int>, dishes: array<int, int>, contexts: array<string, int>}
     */
    private function tallyRecommendations(): array
    {
        if ($this->recommendationTally !== null) {
            return $this->recommendationTally;
        }

        $items = fn () => $this->recommendationItems('recommendation_log_items')->whereBetween('created_at', $this->range());

        $totals = $items()
            ->selectRaw('count(*) as entries, count(distinct recommendation_log_id) as lists, count(distinct case when has_dish_data = 1 then recommendation_log_id end) as lists_with_dishes')
            ->first();

        // Without a filter every list counts, even one that found nothing; with a filter a
        // list counts only if it recommended a matching restaurant.
        $lists = $this->filters->hasRestaurantFilter()
            ? (int) $totals->lists
            : DB::table('recommendation_logs')->whereBetween('created_at', $this->range())->count();

        return $this->recommendationTally = [
            'lists' => $lists,
            'lists_with_dishes' => (int) $totals->lists_with_dishes,
            'entries' => (int) $totals->entries,
            'restaurants' => $items()->selectRaw('restaurant_id, count(*) as total')->groupBy('restaurant_id')->pluck('total', 'restaurant_id')->map(fn ($total) => (int) $total)->all(),
            'dishes' => $this->recommendationItems('recommendation_log_dishes')
                ->whereBetween('created_at', $this->range())
                ->selectRaw('menu_item_id, count(*) as total')
                ->groupBy('menu_item_id')
                ->pluck('total', 'menu_item_id')
                ->map(fn ($total) => (int) $total)
                ->all(),
            'contexts' => $items()->selectRaw('context, count(*) as total')->groupBy('context')->pluck('total', 'context')->map(fn ($total) => (int) $total)->all(),
        ];
    }

    /**
     * Restaurant recommendations shown, windowed like {@see windowCounts()}.
     *
     * @return array<string, mixed>
     */
    private function recommendationWindows(): array
    {
        [$previousStart, $previousEnd] = $this->filters->previousPeriod();
        $start = $this->filters->start();

        if (! $this->filters->hasRestaurantFilter()) {
            $row = RecommendationLog::query()->toBase()
                ->selectRaw(
                    'coalesce(sum(results_count), 0) as total, coalesce(sum(case when created_at >= ? then results_count else 0 end), 0) as current, coalesce(sum(case when created_at >= ? and created_at < ? then results_count else 0 end), 0) as previous, sum(case when created_at >= ? then 1 else 0 end) as lists',
                    [$start, $previousStart, $previousEnd, $start],
                )
                ->where('created_at', '<=', $this->filters->end())
                ->first();

            return [...$this->withChange((int) $row->total, (int) $row->current, (int) $row->previous), 'lists' => (int) $row->lists];
        }

        $row = $this->recommendationItems('recommendation_log_items')
            ->selectRaw(
                'count(*) as total, coalesce(sum(case when created_at >= ? then 1 else 0 end), 0) as current, coalesce(sum(case when created_at >= ? and created_at < ? then 1 else 0 end), 0) as previous, count(distinct case when created_at >= ? then recommendation_log_id end) as lists',
                [$start, $previousStart, $previousEnd, $start],
            )
            ->where('created_at', '<=', $this->filters->end())
            ->first();

        return [...$this->withChange((int) $row->total, (int) $row->current, (int) $row->previous), 'lists' => (int) $row->lists];
    }

    /**
     * Rows of `recommendation_log_items` or `recommendation_log_dishes`, limited to
     * restaurants (archived included) matching the municipality and category filters.
     */
    private function recommendationItems(string $table): QueryBuilder
    {
        return DB::table($table)->when(
            $this->filters->hasRestaurantFilter(),
            fn (QueryBuilder $query) => $query->whereIn('restaurant_id', $this->filteredRestaurantIds()),
        );
    }

    /**
     * IDs of restaurants (archived included) matching the municipality and category
     * filters, looked up once. Large tables are filtered with this list rather than a
     * subquery, which MySQL would re-evaluate for every row.
     *
     * @return list<int>
     */
    private function filteredRestaurantIds(): array
    {
        return $this->filteredRestaurantIds ??= $this->restaurantQuery(withTrashed: true)
            ->pluck('restaurants.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
