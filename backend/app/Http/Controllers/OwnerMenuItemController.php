<?php

namespace App\Http\Controllers;

use App\Http\Requests\MenuItemRequest;
use App\Http\Resources\MenuItemResource;
use App\Models\ActivityLog;
use App\Models\MenuItem;
use App\Services\ImageStore;
use App\Support\RestaurantRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The owner's menu. New dishes always go to the owner's own restaurant; every action is
 * checked with MenuItemPolicy (create, update, delete), so a dish id from another
 * restaurant is refused (403) even if guessed.
 */
class OwnerMenuItemController extends Controller
{
    public function store(MenuItemRequest $request): JsonResponse
    {
        $user = $request->user();
        $restaurant = $user->restaurant;

        abort_if($restaurant === null, Response::HTTP_CONFLICT, OwnerRestaurantController::NO_RESTAURANT);
        Gate::authorize('create', MenuItem::class);

        $item = $restaurant->menuItems()->create(RestaurantRules::menuItemAttributes($request->validated()));

        ActivityLog::record($user, 'menu_item.created', "{$user->name} added {$item->name} to the menu of {$restaurant->name}.", $restaurant);

        return (new MenuItemResource($item->load('category')))
            ->additional(['message' => 'The dish has been added to your menu.'])
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * PUT replaces the dish's details (every required field must be sent); PATCH changes
     * only the fields sent (see MenuItemRequest).
     */
    public function update(MenuItemRequest $request, MenuItem $menuItem): MenuItemResource
    {
        Gate::authorize('update', $menuItem);

        $menuItem->update(RestaurantRules::menuItemAttributes($request->validated()));

        return (new MenuItemResource($menuItem->load('category')))->additional(['message' => 'The dish has been updated.']);
    }

    /**
     * Archive (soft delete) the dish: it leaves the menu but its click history stays valid.
     */
    public function destroy(Request $request, MenuItem $menuItem): JsonResponse
    {
        Gate::authorize('delete', $menuItem);

        $menuItem->delete();

        $user = $request->user();
        ActivityLog::record($user, 'menu_item.deleted', "{$user->name} removed {$menuItem->name} from the menu.", $menuItem->restaurant);

        return response()->json(['message' => 'The dish has been removed from your menu.']);
    }

    public function uploadImage(Request $request, ImageStore $images, MenuItem $menuItem): MenuItemResource
    {
        Gate::authorize('update', $menuItem);
        $request->validate(RestaurantRules::image());

        $menuItem->forceFill(['image_path' => $images->replace($request->file('image'), 'menu-items', $menuItem->image_path)])->save();

        return (new MenuItemResource($menuItem->load('category')))->additional(['message' => 'The dish photo has been updated.']);
    }

    public function deleteImage(ImageStore $images, MenuItem $menuItem): MenuItemResource
    {
        Gate::authorize('update', $menuItem);

        $images->delete($menuItem->image_path);
        $menuItem->forceFill(['image_path' => null])->save();

        return (new MenuItemResource($menuItem->load('category')))->additional(['message' => 'The dish photo has been removed.']);
    }
}
