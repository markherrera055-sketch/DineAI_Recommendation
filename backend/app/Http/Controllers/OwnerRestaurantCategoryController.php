<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveRestaurantCategoriesRequest;
use App\Http\Resources\FoodCategoryResource;
use App\Models\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * The food categories the signed-in owner's restaurant serves. These drive the Explore Map
 * category filter, so customers can find the restaurant by what it serves.
 */
class OwnerRestaurantCategoryController extends Controller
{
    public function show(Request $request): AnonymousResourceCollection
    {
        $restaurant = $request->user()->restaurant;

        abort_if($restaurant === null, Response::HTTP_CONFLICT, 'Please save your restaurant profile first.');

        return FoodCategoryResource::collection($restaurant->categories()->orderBy('food_categories.id')->get());
    }

    public function update(SaveRestaurantCategoriesRequest $request): JsonResponse
    {
        $user = $request->user();
        $restaurant = $user->restaurant;

        abort_if($restaurant === null, Response::HTTP_CONFLICT, 'Please save your restaurant profile first.');

        $restaurant->categories()->sync($request->validated('categories'));

        ActivityLog::record($user, 'restaurant.categories_updated', "{$user->name} updated the food categories of {$restaurant->name}.", $restaurant);

        return FoodCategoryResource::collection($restaurant->categories()->orderBy('food_categories.id')->get())
            ->additional(['message' => 'Your restaurant’s food categories have been saved.'])
            ->response();
    }
}
