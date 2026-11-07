<?php

namespace App\Http\Controllers;

use App\Http\Resources\OwnerRestaurantResource;
use App\Models\Restaurant;
use App\Services\Analytics\RestaurantInsights;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The approved restaurant owner's dashboard and customer insights. Only the signed-in
 * owner's own restaurant is ever read; there is no restaurant id in these routes.
 */
class RestaurantController extends Controller
{
    public function dashboard(Request $request, RestaurantInsights $insights): JsonResponse
    {
        $restaurant = $this->ownRestaurant($request);

        return response()->json([
            'data' => [
                'restaurant' => $restaurant ? new OwnerRestaurantResource($restaurant->load('categories')) : null,
                ...($restaurant && ! $restaurant->trashed() ? $insights->dashboard($restaurant) : []),
            ],
        ]);
    }

    public function insights(Request $request, RestaurantInsights $insights): JsonResponse
    {
        $restaurant = $this->ownRestaurant($request);

        abort_if($restaurant === null, Response::HTTP_CONFLICT, OwnerRestaurantController::NO_RESTAURANT);
        abort_if($restaurant->trashed(), Response::HTTP_CONFLICT, 'Your restaurant listing has been archived by an administrator.');

        return response()->json(['data' => $insights->insights($restaurant)]);
    }

    private function ownRestaurant(Request $request): ?Restaurant
    {
        return $request->user()->restaurant()->withTrashed()->first();
    }
}
