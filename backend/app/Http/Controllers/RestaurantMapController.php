<?php

namespace App\Http\Controllers;

use App\Enums\BudgetRange;
use App\Http\Requests\RestaurantMapRequest;
use App\Http\Resources\MapRestaurantResource;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class RestaurantMapController extends Controller
{
    private const MENU_HIGHLIGHT_LIMIT = 3;

    /**
     * Restaurants with a map pin inside the 2nd District, optionally filtered.
     */
    public function index(RestaurantMapRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $budget = isset($filters['budget']) ? BudgetRange::from($filters['budget']) : null;
        $available = fn (Builder $items) => $items->available();

        $restaurants = Restaurant::query()
            ->mappable()
            ->when($filters['municipality'] ?? null, fn (Builder $query, string $municipality) => $query->where('municipality', $municipality))
            ->when($filters['category'] ?? null, fn (Builder $query, string $slug) => $query->inCategory($slug))
            ->when($budget, fn (Builder $query, BudgetRange $budget) => $query->withinBudget($budget))
            ->withMin(['menuItems as min_price' => $available], 'price')
            ->withMax(['menuItems as max_price' => $available], 'price')
            ->with([
                'categories' => fn ($query) => $query->orderBy('food_categories.id'),
                // With a budget filter, highlight the dishes that made the restaurant match.
                'menuItems' => fn ($query) => $query
                    ->available()
                    ->when($budget, fn (Builder $items, BudgetRange $budget) => $items->withinBudget($budget))
                    ->orderBy('id')
                    ->limit(self::MENU_HIGHLIGHT_LIMIT),
            ])
            ->orderBy('name')
            ->get();

        return MapRestaurantResource::collection($restaurants)
            ->additional(['meta' => ['count' => $restaurants->count()]])
            ->response();
    }
}
