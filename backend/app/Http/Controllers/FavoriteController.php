<?php

namespace App\Http\Controllers;

use App\Enums\InteractionType;
use App\Http\Resources\RestaurantSummaryResource;
use App\Models\Restaurant;
use App\Services\InteractionRecorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The signed-in customer's saved restaurants. Saving and removing are idempotent,
 * so the frontend can toggle the heart without first checking the current state.
 * Duplicates are impossible: `favorites` has a unique (user_id, restaurant_id) index.
 */
class FavoriteController extends Controller
{
    /**
     * Saved restaurants that are still listed, most recently saved first.
     */
    public function index(Request $request): JsonResponse
    {
        $available = fn (Builder $items) => $items->available();

        $restaurants = $request->user()->favoriteRestaurants()
            ->listed()
            ->withMin(['menuItems as min_price' => $available], 'price')
            ->withMax(['menuItems as max_price' => $available], 'price')
            ->withCount('visibleReviews as reviews_count')
            ->withAvg('visibleReviews as rating_average', 'rating')
            ->with(['categories' => fn ($query) => $query->orderBy('food_categories.id')])
            ->orderByPivot('created_at', 'desc')
            ->get()
            ->each(fn (Restaurant $restaurant) => $restaurant->setAttribute('is_favorite', true));

        return RestaurantSummaryResource::collection($restaurants)
            ->additional(['meta' => ['count' => $restaurants->count()]])
            ->response();
    }

    public function store(Request $request, InteractionRecorder $recorder, int $id): JsonResponse
    {
        $restaurant = Restaurant::findListedOrFail($id);
        $customer = $request->user();

        $changes = $customer->favoriteRestaurants()->syncWithoutDetaching([$restaurant->id]);
        $added = $changes['attached'] !== [];

        if ($added) {
            $recorder->record($customer, InteractionType::FavoriteAdded, $restaurant);
        }

        return response()->json([
            'data' => ['restaurant_id' => $restaurant->id, 'is_favorite' => true],
            'message' => "{$restaurant->name} has been saved to your favorites.",
        ], $added ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    public function destroy(Request $request, InteractionRecorder $recorder, int $id): JsonResponse
    {
        $restaurant = Restaurant::findListedOrFail($id);
        $customer = $request->user();

        if ($customer->favoriteRestaurants()->detach($restaurant->id) > 0) {
            $recorder->record($customer, InteractionType::FavoriteRemoved, $restaurant);
        }

        return response()->json([
            'data' => ['restaurant_id' => $restaurant->id, 'is_favorite' => false],
            'message' => "{$restaurant->name} has been removed from your favorites.",
        ]);
    }
}
