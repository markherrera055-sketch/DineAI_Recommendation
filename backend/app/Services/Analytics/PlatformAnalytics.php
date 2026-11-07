<?php

namespace App\Services\Analytics;

use App\Enums\AccountStatus;
use App\Enums\BudgetRange;
use App\Enums\InteractionType;
use App\Enums\Municipality;
use App\Enums\RestaurantStatus;
use App\Enums\UserRole;
use App\Models\CustomerInteraction;
use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\RecommendationLog;
use App\Models\Restaurant;
use App\Models\Review;
use App\Models\ReviewReport;
use App\Models\User;
use App\Models\UserPreference;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * System-wide statistics for administrators. Every number is a live database query;
 * nothing is estimated or hardcoded.
 */
class PlatformAnalytics
{
    private const TOP = 5;

    /**
     * @return array<string, int>
     */
    public function totals(): array
    {
        $owners = fn () => User::query()->withRole(UserRole::RestaurantOwner);
        $since = now()->subDays(30);

        return [
            'total_customers' => User::query()->withRole(UserRole::Customer)->count(),
            'total_restaurant_owners' => $owners()->count(),
            'total_restaurants' => Restaurant::query()->count(),
            // Restaurants customers can currently see.
            'approved_restaurants' => Restaurant::query()->listed()->count(),
            'pending_applications' => $owners()->where('status', AccountStatus::Pending)->count(),
            'rejected_applications' => $owners()->where('status', AccountStatus::Rejected)->count(),
            'suspended_accounts' => User::query()->where('status', AccountStatus::Suspended)->count(),
            'suspended_restaurants' => Restaurant::query()->where('status', RestaurantStatus::Suspended)->count(),
            'archived_restaurants' => Restaurant::onlyTrashed()->count(),
            'total_menu_items' => MenuItem::query()->count(),
            'available_menu_items' => MenuItem::query()->where('is_available', true)->count(),
            'total_reviews' => Review::query()->count(),
            'hidden_reviews' => Review::query()->whereNotNull('hidden_at')->count(),
            'open_reports' => ReviewReport::query()->open()->count(),
            'total_favorites' => DB::table('favorites')->count(),
            'total_food_categories' => FoodCategory::query()->count(),
            'recommendations_shown_30d' => (int) RecommendationLog::query()->where('created_at', '>=', $since)->sum('results_count'),
            'recommendation_clicks_30d' => CustomerInteraction::query()->where('type', InteractionType::RecommendationClick)->where('created_at', '>=', $since)->count(),
            'customers_with_preferences' => UserPreference::query()->where('is_completed', true)->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function report(int $days): array
    {
        $since = now()->subDays($days - 1)->startOfDay();

        return [
            'period' => ['days' => $days, 'from' => $since->toDateString(), 'to' => now()->toDateString()],
            'popular_restaurants' => $this->popularRestaurants($since),
            'most_favorited_restaurants' => $this->mostFavorited(),
            'top_rated_restaurants' => $this->topRated(),
            'popular_menu_items' => $this->popularMenuItems($since),
            'category_preferences' => $this->categoryPreferences(),
            'budget_preferences' => $this->budgetPreferences(),
            'location_preferences' => $this->locationPreferences(),
            'ratings' => $this->ratingStats(),
            'recommendations' => $this->recommendationActivity($since),
            'top_searches' => $this->topSearches($since),
            'daily_activity' => $this->dailyActivity($since, $days),
        ];
    }

    /**
     * Most viewed and clicked restaurants in the period.
     *
     * @return list<array<string, mixed>>
     */
    private function popularRestaurants(CarbonInterface $since): array
    {
        $engagement = fn (Builder $events) => $events->whereIn('type', InteractionType::engagement())->where('created_at', '>=', $since);

        return Restaurant::query()
            ->whereHas('interactions', $engagement)
            ->withCount(['interactions as engagement' => $engagement])
            ->orderByDesc('engagement')
            ->orderBy('name')
            ->limit(self::TOP)
            ->get()
            ->map(fn (Restaurant $restaurant) => [
                'id' => $restaurant->id,
                'name' => $restaurant->name,
                'municipality_label' => $restaurant->municipality->label(),
                'value' => (int) $restaurant->engagement,
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function mostFavorited(): array
    {
        return Restaurant::query()
            ->whereHas('favoritedBy')
            ->withCount('favoritedBy')
            ->orderByDesc('favorited_by_count')
            ->orderBy('name')
            ->limit(self::TOP)
            ->get()
            ->map(fn (Restaurant $restaurant) => [
                'id' => $restaurant->id,
                'name' => $restaurant->name,
                'municipality_label' => $restaurant->municipality->label(),
                'value' => (int) $restaurant->favorited_by_count,
            ])
            ->all();
    }

    /**
     * Highest average rating among restaurants with at least two visible reviews.
     *
     * @return list<array<string, mixed>>
     */
    private function topRated(): array
    {
        return Restaurant::query()
            ->has('visibleReviews', '>=', 2)
            ->withCount('visibleReviews as reviews_count')
            ->withAvg('visibleReviews as rating_average', 'rating')
            ->orderByDesc('rating_average')
            ->orderByDesc('reviews_count')
            ->limit(self::TOP)
            ->get()
            ->map(fn (Restaurant $restaurant) => [
                'id' => $restaurant->id,
                'name' => $restaurant->name,
                'municipality_label' => $restaurant->municipality->label(),
                'value' => round((float) $restaurant->rating_average, 1),
                'reviews_count' => (int) $restaurant->reviews_count,
            ])
            ->all();
    }

    /**
     * Most clicked dishes in the period.
     *
     * @return list<array<string, mixed>>
     */
    private function popularMenuItems(CarbonInterface $since): array
    {
        $clicks = fn (Builder $events) => $events->where('type', InteractionType::MenuItemClick)->where('created_at', '>=', $since);

        return MenuItem::query()
            ->with(['restaurant' => fn ($query) => $query->withTrashed()])
            ->whereHas('interactions', $clicks)
            ->withCount(['interactions as clicks' => $clicks])
            ->orderByDesc('clicks')
            ->orderBy('name')
            ->limit(self::TOP)
            ->get()
            ->map(fn (MenuItem $item) => [
                'id' => $item->id,
                'name' => $item->name,
                'restaurant' => $item->restaurant?->name,
                'price' => (float) $item->price,
                'value' => (int) $item->clicks,
            ])
            ->all();
    }

    /**
     * How many customers chose each food category during personalization.
     *
     * @return list<array<string, mixed>>
     */
    public function categoryPreferences(?Municipality $municipality = null): array
    {
        $customers = fn (Builder $preferences) => $preferences
            ->where('is_completed', true)
            ->when($municipality, fn (Builder $query, Municipality $place) => $query->where('preferred_location', $place));

        return FoodCategory::query()
            ->withCount(['userPreferences as customers' => $customers])
            ->orderByDesc('customers')
            ->orderBy('name')
            ->get()
            ->map(fn (FoodCategory $category) => ['id' => $category->id, 'name' => $category->name, 'value' => (int) $category->customers])
            ->all();
    }

    /**
     * @return list<array{value: string, label: string, customers: int}>
     */
    public function budgetPreferences(?Municipality $municipality = null): array
    {
        $counts = UserPreference::query()
            ->where('is_completed', true)
            ->when($municipality, fn (Builder $query, Municipality $place) => $query->where('preferred_location', $place))
            ->toBase()
            ->selectRaw('budget_range, count(*) as total')
            ->groupBy('budget_range')
            ->pluck('total', 'budget_range');

        return array_map(fn (array $option) => [...$option, 'customers' => (int) ($counts[$option['value']] ?? 0)], BudgetRange::options());
    }

    /**
     * @return list<array{value: string, label: string, customers: int}>
     */
    private function locationPreferences(): array
    {
        $counts = UserPreference::query()
            ->where('is_completed', true)
            ->toBase()
            ->selectRaw('preferred_location, count(*) as total')
            ->groupBy('preferred_location')
            ->pluck('total', 'preferred_location');

        return [
            ...array_map(fn (array $option) => [...$option, 'customers' => (int) ($counts[$option['value']] ?? 0)], Municipality::options()),
            ['value' => '', 'label' => 'Anywhere', 'customers' => (int) ($counts[''] ?? 0)],
        ];
    }

    /**
     * @return array{average: float|null, count: int, distribution: array<int, int>}
     */
    private function ratingStats(): array
    {
        $totals = Review::query()->visible()->toBase()->selectRaw('rating, count(*) as total')->groupBy('rating')->pluck('total', 'rating');
        $count = (int) $totals->sum();

        return [
            'average' => $count > 0 ? round($totals->map(fn ($total, $rating) => $rating * $total)->sum() / $count, 2) : null,
            'count' => $count,
            'distribution' => collect([5, 4, 3, 2, 1])->mapWithKeys(fn (int $rating) => [$rating => (int) ($totals[$rating] ?? 0)])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function recommendationActivity(CarbonInterface $since): array
    {
        $logs = RecommendationLog::query()->where('created_at', '>=', $since);
        $byContext = (clone $logs)->toBase()->selectRaw('context, count(*) as lists, sum(results_count) as shown')->groupBy('context')->get()->keyBy('context');
        $clicks = CustomerInteraction::query()->where('type', InteractionType::RecommendationClick)->where('created_at', '>=', $since)->count();
        $shown = (int) (clone $logs)->sum('results_count');

        return [
            'lists_generated' => (clone $logs)->count(),
            'restaurants_shown' => $shown,
            'clicks' => $clicks,
            'click_through_rate' => $shown > 0 ? round($clicks / $shown * 100, 1) : null,
            'customers_served' => (clone $logs)->distinct()->count('user_id'),
            'empty_results' => (clone $logs)->where('results_count', 0)->count(),
            'by_context' => collect([RecommendationLog::CONTEXT_DISCOVER => 'Discover feed', RecommendationLog::CONTEXT_CHATBOT => 'Chatbot'])
                ->map(fn (string $label, string $context) => [
                    'context' => $context,
                    'label' => $label,
                    'lists' => (int) ($byContext[$context]->lists ?? 0),
                    'shown' => (int) ($byContext[$context]->shown ?? 0),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return list<array{query: string, value: int}>
     */
    private function topSearches(CarbonInterface $since): array
    {
        return CustomerInteraction::query()
            ->where('type', InteractionType::Search)
            ->where('created_at', '>=', $since)
            ->whereNotNull('search_query')
            ->toBase()
            ->selectRaw('search_query, count(*) as total')
            ->groupBy('search_query')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($row) => ['query' => $row->search_query, 'value' => (int) $row->total])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dailyActivity(CarbonInterface $since, int $days): array
    {
        $rows = CustomerInteraction::query()
            ->where('created_at', '>=', $since)
            ->toBase()
            ->selectRaw('DATE(created_at) as day, type, count(*) as total')
            ->groupByRaw('DATE(created_at), type')
            ->get()
            ->groupBy('day');

        return collect(range(0, $days - 1))->map(function (int $offset) use ($since, $rows) {
            $day = $since->copy()->addDays($offset)->toDateString();
            $totals = $rows->get($day, collect())->pluck('total', 'type');

            return [
                'date' => $day,
                'views' => (int) ($totals[InteractionType::RestaurantView->value] ?? 0),
                'clicks' => (int) ($totals[InteractionType::MenuItemClick->value] ?? 0) + (int) ($totals[InteractionType::RecommendationClick->value] ?? 0),
                'searches' => (int) ($totals[InteractionType::Search->value] ?? 0),
                'favorites' => (int) ($totals[InteractionType::FavoriteAdded->value] ?? 0),
                'reviews' => (int) ($totals[InteractionType::ReviewPosted->value] ?? 0),
            ];
        })->all();
    }
}
