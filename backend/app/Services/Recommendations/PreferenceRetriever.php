<?php

namespace App\Services\Recommendations;

use App\Enums\InteractionType;
use App\Models\User;
use App\Models\UserPreference;
use Illuminate\Support\Facades\DB;

/**
 * Step 1 of the recommendation flow: load what the customer told DineAI during
 * onboarding, plus categories learned from what they did since.
 *
 * Learned categories come from restaurants the customer saved as a favorite, rated
 * 4★ or higher, or opened at least twice in the last 60 days. A brand-new customer
 * has none, so only the onboarding answers are used (cold start).
 */
class PreferenceRetriever
{
    private const REPEAT_VIEW_THRESHOLD = 2;

    private const VIEW_HISTORY_DAYS = 60;

    /**
     * @param  array{latitude: float, longitude: float}|null  $origin  the device location, if the customer shared it
     */
    public function forCustomer(User $customer, ?array $origin = null): PreferenceProfile
    {
        return $this->fromPreference($customer, $customer->preference()->with('categories')->first(), $origin);
    }

    /**
     * Same as forCustomer(), for a caller that has already loaded the customer's saved
     * preference (with its categories), so it isn't queried twice.
     *
     * @param  array{latitude: float, longitude: float}|null  $origin
     */
    public function fromPreference(User $customer, ?UserPreference $preference, ?array $origin = null): PreferenceProfile
    {
        $budget = $preference?->budget_range;

        return new PreferenceProfile(
            categoryIds: $preference?->categories->pluck('id')->all() ?? [],
            categoryNames: $preference?->categories->pluck('name', 'id')->all() ?? [],
            maxPrice: $budget?->maxPrice(),
            budgetLabel: $budget?->label(),
            municipality: $preference?->preferred_location?->isInSecondDistrict() ? $preference->preferred_location : null,
            origin: $origin,
            foodAttributes: $preference?->food_attributes ?? [],
            learnedCategoryIds: $this->learnedCategoryIds($customer),
        );
    }

    /**
     * @return list<int>
     */
    private function learnedCategoryIds(User $customer): array
    {
        $favorites = DB::table('favorites')->where('user_id', $customer->id)->select('restaurant_id');

        $likedReviews = DB::table('reviews')
            ->where('user_id', $customer->id)
            ->where('rating', '>=', 4)
            ->select('restaurant_id');

        $repeatViews = DB::table('customer_interactions')
            ->where('user_id', $customer->id)
            ->where('type', InteractionType::RestaurantView->value)
            ->where('created_at', '>=', now()->subDays(self::VIEW_HISTORY_DAYS))
            ->whereNotNull('restaurant_id')
            ->groupBy('restaurant_id')
            ->havingRaw('count(*) >= ?', [self::REPEAT_VIEW_THRESHOLD])
            ->select('restaurant_id');

        return DB::table('food_category_restaurant')
            ->whereIn('restaurant_id', $favorites->union($likedReviews)->union($repeatViews))
            ->distinct()
            ->orderBy('food_category_id')
            ->pluck('food_category_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
