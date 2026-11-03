<?php

namespace App\Http\Controllers;

use App\Http\Requests\MenuItemRequest;
use App\Http\Resources\MenuItemResource;
use App\Models\ActivityLog;
use App\Models\MenuItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Menu items of the signed-in owner's restaurant. MenuItemPolicy blocks items of other restaurants.
 */
class OwnerMenuItemController extends Controller
{
    public function store(MenuItemRequest $request): JsonResponse
    {
        $user = $request->user();
        $restaurant = $user->restaurant;

        abort_if($restaurant === null, Response::HTTP_CONFLICT, 'Please save your restaurant profile before adding dishes.');

        $item = $restaurant->menuItems()->create($request->validated());

        ActivityLog::record($user, 'menu_item.created', "{$user->name} added {$item->name} to the menu of {$restaurant->name}.", $restaurant);

        return (new MenuItemResource($item))
            ->additional(['message' => 'The dish has been added to your menu.'])
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(MenuItemRequest $request, MenuItem $menuItem): MenuItemResource
    {
        Gate::authorize('manage', $menuItem);

        $menuItem->update($request->validated());

        return (new MenuItemResource($menuItem))->additional(['message' => 'The dish has been updated.']);
    }

    public function destroy(Request $request, MenuItem $menuItem): JsonResponse
    {
        Gate::authorize('manage', $menuItem);

        $menuItem->delete();

        $user = $request->user();
        ActivityLog::record($user, 'menu_item.deleted', "{$user->name} removed {$menuItem->name} from the menu.", $menuItem->restaurant);

        return response()->json(['message' => 'The dish has been removed from your menu.']);
    }
}
