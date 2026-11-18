<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateOwnerRestaurantRequest;
use App\Http\Resources\OwnerRestaurantResource;
use App\Models\ActivityLog;
use App\Models\Restaurant;
use App\Services\ImageStore;
use App\Support\RestaurantRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The signed-in owner's own restaurant profile. The restaurant is always looked up from
 * the session user, so an owner can never reach another owner's restaurant.
 */
class OwnerRestaurantController extends Controller
{
    public const NO_RESTAURANT = 'No restaurant has been assigned to your account yet. Please contact a DineAI administrator.';

    public function show(Request $request): JsonResponse
    {
        $restaurant = $request->user()->restaurant()->withTrashed()
            ->with(['categories' => fn ($query) => $query->orderBy('food_categories.id'), 'menuItems' => fn ($query) => $query->with('category')->orderBy('id')])
            ->first();

        return response()->json(['data' => $restaurant ? new OwnerRestaurantResource($restaurant) : null]);
    }

    /**
     * Update the owner's assigned restaurant. Owners never create restaurant records here:
     * administrators add restaurants and assign them, which keeps one record per restaurant.
     */
    public function update(UpdateOwnerRestaurantRequest $request): JsonResponse
    {
        $user = $request->user();
        $restaurant = $this->requireRestaurant($request);

        $restaurant->update(RestaurantRules::profileAttributes($request->validated()));

        ActivityLog::record($user, 'restaurant.updated', "{$user->name} updated the profile of {$restaurant->name}.", $restaurant);

        return $this->respond($restaurant, 'Your restaurant profile has been saved.');
    }

    public function uploadImage(Request $request, ImageStore $images): JsonResponse
    {
        $request->validate(RestaurantRules::image());
        $restaurant = $this->requireRestaurant($request);

        $restaurant->forceFill(['image_path' => $images->replace($request->file('image'), 'restaurants', $restaurant->image_path)])->save();

        return $this->respond($restaurant, 'Your restaurant photo has been updated.');
    }

    public function deleteImage(Request $request, ImageStore $images): JsonResponse
    {
        $restaurant = $this->requireRestaurant($request);

        $images->delete($restaurant->image_path);
        $restaurant->forceFill(['image_path' => null])->save();

        return $this->respond($restaurant, 'Your restaurant photo has been removed.');
    }

    private function ensureNotArchived(Request $request): void
    {
        abort_if(
            (bool) $request->user()->restaurant()->onlyTrashed()->exists(),
            Response::HTTP_CONFLICT,
            'Your restaurant listing has been archived by an administrator. Please contact DineAI support.',
        );
    }

    private function requireRestaurant(Request $request): Restaurant
    {
        $this->ensureNotArchived($request);
        $restaurant = $request->user()->restaurant;

        abort_if($restaurant === null, Response::HTTP_CONFLICT, self::NO_RESTAURANT);

        return $restaurant;
    }

    private function respond(Restaurant $restaurant, string $message): JsonResponse
    {
        $restaurant->load(['categories' => fn ($query) => $query->orderBy('food_categories.id'), 'menuItems' => fn ($query) => $query->with('category')->orderBy('id')]);

        return (new OwnerRestaurantResource($restaurant))->additional(['message' => $message])->response();
    }
}
