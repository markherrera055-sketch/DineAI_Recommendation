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
     * A listed restaurant's public page. Hidden, suspended and archived restaurants
     * respond as if they didn't exist; there is no sample-data fallback.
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
            'is_sample' => false,
            'restaurant' => (new RestaurantDetailsResource($restaurant))->resolve(),
        ]);
    }
}
