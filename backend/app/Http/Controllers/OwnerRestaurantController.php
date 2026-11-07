<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateOwnerRestaurantRequest;
use App\Http\Resources\OwnerRestaurantResource;
use App\Models\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An approved owner's own restaurant. The restaurant is always looked up through the
 * signed-in user, so no request can reach another owner's record.
 */
class OwnerRestaurantController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $restaurant = $request->user()->restaurant()->with(['menuItems' => fn ($query) => $query->orderBy('id')])->first();

        return response()->json(['data' => $restaurant ? new OwnerRestaurantResource($restaurant) : null]);
    }

    /**
     * Update the profile, or create it for owners who registered before applications existed.
     */
    public function update(UpdateOwnerRestaurantRequest $request): JsonResponse
    {
        $user = $request->user();
        $restaurant = $user->restaurant()->updateOrCreate([], $request->validated());

        ActivityLog::record($user, 'restaurant.updated', "{$user->name} updated the profile of {$restaurant->name}.", $restaurant);

        return (new OwnerRestaurantResource($restaurant->load(['menuItems' => fn ($query) => $query->orderBy('id')])))
            ->additional(['message' => 'Your restaurant profile has been saved.'])
            ->response();
    }
}
