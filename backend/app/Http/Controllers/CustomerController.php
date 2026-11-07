<?php

namespace App\Http\Controllers;

use App\Enums\BudgetRange;
use App\Enums\Municipality;
use App\Http\Resources\FoodCategoryResource;
use App\Http\Resources\RecommendationResource;
use App\Http\Resources\RestaurantDetailsResource;
use App\Http\Resources\UserPreferenceResource;
use App\Models\FoodCategory;
use App\Models\RecommendationLog;
use App\Models\Restaurant;
use App\Services\Recommendations\PreferenceRetriever;
use App\Services\Recommendations\RecommendationEngine;
use App\Services\Recommendations\RecommendationRecorder;
use App\Support\SampleData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer's Discover feed and restaurant pages, built from database records.
 * The chatbot still returns illustrative sample data.
 */
class CustomerController extends Controller
{
    private const FEED_SIZE = 6;

    /**
     * Personalized recommendations plus the category and filter choices for the page.
     *
     * Optional `latitude`/`longitude` (the device location) are used for distance only when
     * they fall inside the 2nd District; otherwise the preferred municipality is used.
     */
    public function discover(
        Request $request,
        PreferenceRetriever $preferences,
        RecommendationEngine $engine,
        RecommendationRecorder $recorder,
    ): JsonResponse {
        $location = $request->validate([
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
        ]);

        $customer = $request->user();
        $origin = $this->originInsideDistrict($location);
        $profile = $preferences->forCustomer($customer, $origin);
        $recommendations = $engine->recommend($profile, self::FEED_SIZE);

        $recorder->record($customer, RecommendationLog::CONTEXT_DISCOVER, $profile, $recommendations);

        $categories = FoodCategory::query()
            ->withCount(['restaurants as listed_restaurants_count' => fn (Builder $restaurants) => $restaurants->listed()->inSecondDistrict()])
            ->orderBy('id')
            ->get();

        return response()->json([
            'preferences' => ($preference = $customer->preference()->with('categories')->first())
                ? new UserPreferenceResource($preference)
                : null,
            'recommendations' => RecommendationResource::collection($recommendations),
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
            ],
        ]);
    }

    public function chatbot(): JsonResponse
    {
        return response()->json(SampleData::chatbot());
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
