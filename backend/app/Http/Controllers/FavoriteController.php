<?php

namespace App\Http\Controllers;

use App\Http\Resources\MapRestaurantResource;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The signed-in customer's saved restaurants. Saving and removing are idempotent,
 * so the frontend can toggle the heart without first checking the current state.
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
            ->with(['categories' => fn ($query) => $query->orderBy('food_categories.id')])
            ->orderByPivot('created_at', 'desc')
            ->get();

        return MapRestaurantResource::collection($restaurants)
            ->additional(['meta' => ['count' => $restaurants->count()]])
            ->response();
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $restaurant = Restaurant::findListedOrFail($id);

        $changes = $request->user()->favoriteRestaurants()->syncWithoutDetaching([$restaurant->id]);

        return response()->json([
            'data' => ['restaurant_id' => $restaurant->id, 'is_favorite' => true],
            'message' => "{$restaurant->name} has been saved to your favorites.",
        ], $changes['attached'] === [] ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $restaurant = Restaurant::findListedOrFail($id);

        $request->user()->favoriteRestaurants()->detach($restaurant->id);

        return response()->json([
            'data' => ['restaurant_id' => $restaurant->id, 'is_favorite' => false],
            'message' => "{$restaurant->name} has been removed from your favorites.",
        ]);
    }
}
