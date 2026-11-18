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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * System-wide statistics for administrators. Every number is a live database query;
 * nothing is estimated or hardcoded.
 */
class PlatformAnalytics
{
    /**
     * @return array<string, int>
     */
    public function totals(): array
    {
        $since = now()->subDays(30);

        // Related counts are read together with conditional sums: one query per table.
        $users = User::query()->toBase()->selectRaw(
            'sum(case when role = ? then 1 else 0 end) as customers, sum(case when role = ? then 1 else 0 end) as owners, sum(case when role = ? and status = ? then 1 else 0 end) as pending, sum(case when role = ? and status = ? then 1 else 0 end) as rejected, sum(case when status = ? then 1 else 0 end) as suspended',
            [UserRole::Customer->value, UserRole::RestaurantOwner->value, UserRole::RestaurantOwner->value, AccountStatus::Pending->value, UserRole::RestaurantOwner->value, AccountStatus::Rejected->value, AccountStatus::Suspended->value],
        )->first();
        $restaurants = Restaurant::withTrashed()->toBase()->selectRaw(
            'sum(case when deleted_at is null then 1 else 0 end) as total, sum(case when deleted_at is null and status = ? then 1 else 0 end) as suspended, sum(case when deleted_at is not null then 1 else 0 end) as archived',
            [RestaurantStatus::Suspended->value],
        )->first();
        $menuItems = MenuItem::query()->toBase()->selectRaw('count(*) as total, sum(case when is_available = 1 then 1 else 0 end) as available')->first();
        $reviews = Review::query()->toBase()->selectRaw('count(*) as total, sum(case when hidden_at is not null then 1 else 0 end) as hidden')->first();

        return [
            'total_customers' => (int) $users->customers,
            'total_restaurant_owners' => (int) $users->owners,
            'total_restaurants' => (int) $restaurants->total,
            // Restaurants customers can currently see.
            'approved_restaurants' => Restaurant::query()->listed()->count(),
            'pending_applications' => (int) $users->pending,
            'rejected_applications' => (int) $users->rejected,
            'suspended_accounts' => (int) $users->suspended,
            'suspended_restaurants' => (int) $restaurants->suspended,
            'archived_restaurants' => (int) $restaurants->archived,
            'total_menu_items' => (int) $menuItems->total,
            'available_menu_items' => (int) $menuItems->available,
            'total_reviews' => (int) $reviews->total,
            'hidden_reviews' => (int) $reviews->hidden,
            'open_reports' => ReviewReport::query()->open()->count(),
            'total_favorites' => DB::table('favorites')->count(),
            'total_food_categories' => FoodCategory::query()->count(),
            'recommendations_shown_30d' => (int) RecommendationLog::query()->where('created_at', '>=', $since)->sum('results_count'),
            'recommendation_clicks_30d' => CustomerInteraction::query()->where('type', InteractionType::RecommendationClick)->where('created_at', '>=', $since)->count(),
            'customers_with_preferences' => UserPreference::query()->where('is_completed', true)->count(),
        ];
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
     * How many customers chose each budget range, optionally only those preferring a
     * municipality or who chose a food category.
     *
     * @return list<array{value: string, label: string, customers: int}>
     */
    public function budgetPreferences(?Municipality $municipality = null, ?FoodCategory $category = null): array
    {
        $counts = UserPreference::query()
            ->where('is_completed', true)
            ->when($municipality, fn (Builder $query, Municipality $place) => $query->where('preferred_location', $place))
            ->when($category, fn (Builder $query, FoodCategory $chosen) => $query->whereHas('categories', fn (Builder $categories) => $categories->whereKey($chosen->id)))
            ->toBase()
            ->selectRaw('budget_range, count(*) as total')
            ->groupBy('budget_range')
            ->pluck('total', 'budget_range');

        return array_map(fn (array $option) => [...$option, 'customers' => (int) ($counts[$option['value']] ?? 0)], BudgetRange::options());
    }
}
