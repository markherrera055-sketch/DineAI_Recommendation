<?php

namespace App\Http\Controllers;

use App\Enums\BudgetRange;
use App\Enums\Municipality;
use App\Http\Resources\DishRecommendationResource;
use App\Http\Resources\FoodCategoryResource;
use App\Http\Resources\RecommendationResource;
use App\Http\Resources\RestaurantDetailsResource;
use App\Http\Resources\UserPreferenceResource;
use App\Models\FoodCategory;
use App\Models\RecommendationLog;
use App\Models\Restaurant;
use App\Services\Recommendations\Behavior\ImplicitPreferences;
use App\Services\Recommendations\Hybrid\HybridRanker;
use App\Services\Recommendations\Hybrid\PersonalSignalsResolver;
use App\Services\Recommendations\PreferenceRetriever;
use App\Services\Recommendations\RecommendationEngine;
use App\Services\Recommendations\RecommendationRecorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer's Discover feed and restaurant pages, built from database records.
 */
class CustomerController extends Controller
{
    private const FEED_SIZE = 6;

    private const DISH_FEED_SIZE = 8;

    /**
     * Personalized restaurant and dish recommendations plus the category and filter
     * choices for the page.
     *
     * Optional `latitude`/`longitude` (the device location) are used for distance only when
     * they fall inside the 2nd District; otherwise the preferred municipality is used.
     *
     * The content-based order is adjusted by the customer's learned interests and, once a
     * valid KNN model is active and the customer has enough history, collaborative scores
     * (see HybridRanker). `meta.personalization` says which were used.
     */
    public function discover(
        Request $request,
        PreferenceRetriever $preferences,
        RecommendationEngine $engine,
        RecommendationRecorder $recorder,
        PersonalSignalsResolver $signals,
        ImplicitPreferences $implicit,
    ): JsonResponse {
        $location = $request->validate([
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
        ]);

        $customer = $request->user();
        $origin = $this->originInsideDistrict($location);
        $preference = $customer->preference()->with('categories')->first();
        $hybrid = HybridRanker::for($signals->forCustomer($customer, $preference));
        $profile = $implicit->apply($preferences->fromPreference($customer, $preference, $origin), $hybrid);
        $feed = $engine->feed($profile, self::FEED_SIZE, self::DISH_FEED_SIZE, hybrid: $hybrid);
        $recommendations = $feed->restaurants;

        $recorder->record($customer, RecommendationLog::CONTEXT_DISCOVER, $profile, $recommendations, $hybrid->toLog());

        $categories = FoodCategory::query()
            ->withCount(['restaurants as listed_restaurants_count' => fn (Builder $restaurants) => $restaurants->listed()->inSecondDistrict()])
            ->orderBy('id')
            ->get();

        return response()->json([
            'preferences' => $preference ? new UserPreferenceResource($preference) : null,
            'recommendations' => RecommendationResource::collection($recommendations),
            'dish_recommendations' => DishRecommendationResource::collection($feed->dishes),
            'categories' => $categories->map(fn (FoodCategory $category) => [
                ...(new FoodCategoryResource($category))->resolve(),
                'restaurants_count' => $category->listed_restaurants_count,
            ]),
            'options' => [
                'budget_ranges' => BudgetRange::options(),
                'locations' => Municipality::options(),
            ],
            'meta' => [
                'used_device_location' => $origin !== null,
                'device_location_ignored' => $location !== [] && isset($location['latitude']) && $origin === null,
                'listed_restaurants' => Restaurant::query()->listed()->inSecondDistrict()->count(),
                'personalization' => $hybrid->summary(),
                'interest_categories' => array_map(fn (int $id) => [
                    'id' => $id,
                    'name' => $profile->categoryNames[$id] ?? null,
                    'price_cap' => $profile->interestPriceCaps[$id] ?? null,
                ], $profile->interestCategoryIds),
            ],
        ]);
    }

    /**
     * A listed restaurant's public page. Hidden, suspended and archived restaurants
     * respond as if they didn't exist.
     */
    public function restaurant(int $id): JsonResponse
    {
        $restaurant = Restaurant::query()
            ->listed()
            ->inSecondDistrict()
            ->with([
                'categories' => fn ($query) => $query->orderBy('food_categories.id'),
                'menuItems' => fn ($query) => $query->available()->with('category')->orderBy('food_category_id')->orderBy('name'),
            ])
            ->find($id);

        abort_if($restaurant === null, 404, 'Restaurant not found.');

        return response()->json([
            'restaurant' => (new RestaurantDetailsResource($restaurant))->resolve(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $location
     * @return array{latitude: float, longitude: float}|null
     */
    private function originInsideDistrict(array $location): ?array
    {
        if (! isset($location['latitude'], $location['longitude'])) {
            return null;
        }

        $bounds = Restaurant::DISTRICT_BOUNDS;
        $latitude = (float) $location['latitude'];
        $longitude = (float) $location['longitude'];

        $inside = $latitude >= $bounds['south'] && $latitude <= $bounds['north']
            && $longitude >= $bounds['west'] && $longitude <= $bounds['east'];

        return $inside ? ['latitude' => $latitude, 'longitude' => $longitude] : null;
    }
}
