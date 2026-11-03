<?php

namespace App\Http\Controllers;

use App\Http\Resources\RestaurantDetailsResource;
use App\Models\Restaurant;
use App\Support\SampleData;
use Illuminate\Http\JsonResponse;

/**
 * Customer-only screens. Most return illustrative sample data for the UI prototype.
 */
class CustomerController extends Controller
{
    public function discover(): JsonResponse
    {
        return response()->json(SampleData::discover());
    }

    public function chatbot(): JsonResponse
    {
        return response()->json(SampleData::chatbot());
    }

    /**
     * Registered restaurants come from the database; unknown ids fall back to the sample restaurants.
     * Restaurants whose owner isn't approved are hidden as if they didn't exist.
     */
    public function restaurant(int $id): JsonResponse
    {
        $restaurant = Restaurant::with([
            'categories' => fn ($query) => $query->orderBy('food_categories.id'),
            'menuItems' => fn ($query) => $query->available()->orderBy('id'),
        ])->find($id);

        if ($restaurant) {
            abort_unless(Restaurant::query()->listed()->whereKey($id)->exists(), 404, 'Restaurant not found.');

            return response()->json([
                'is_sample' => false,
                'restaurant' => (new RestaurantDetailsResource($restaurant))->resolve(),
            ]);
        }

        $payload = SampleData::restaurant($id);

        abort_if($payload === null, 404, 'Restaurant not found.');

        return response()->json($payload);
    }
}
