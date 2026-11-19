<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminMenuItemRequest;
use App\Http\Resources\MenuItemResource;
use App\Models\ActivityLog;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Services\ImageStore;
use App\Support\RestaurantRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menu management across every restaurant. Every dish belongs to an existing,
 * non-archived restaurant (validated in AdminMenuItemRequest).
 */
class MenuItemController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'restaurant_id' => ['nullable', 'integer'],
            'food_category_id' => ['nullable', 'integer'],
            'availability' => ['nullable', Rule::in(['available', 'unavailable', 'archived'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $items = MenuItem::query()
            ->with(['restaurant' => fn ($query) => $query->withTrashed(), 'category'])
            ->when($filters['restaurant_id'] ?? null, fn (Builder $query, int $id) => $query->where('restaurant_id', $id))
            ->when($filters['food_category_id'] ?? null, fn (Builder $query, int $id) => $query->where('food_category_id', $id))
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $match) => $match
                ->where('name', 'like', "%{$search}%")
                ->orWhereHas('restaurant', fn (Builder $restaurant) => $restaurant->where('name', 'like', "%{$search}%"))))
            ->when($filters['availability'] ?? null, fn (Builder $query, string $availability) => match ($availability) {
                'archived' => $query->onlyTrashed(),
                'available' => $query->where('is_available', true),
                default => $query->where('is_available', false),
            })
            ->orderBy('restaurant_id')
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return MenuItemResource::collection($items)->additional([
            'counts' => [
                'all' => MenuItem::query()->count(),
                'available' => MenuItem::query()->where('is_available', true)->count(),
                'unavailable' => MenuItem::query()->where('is_available', false)->count(),
                'archived' => MenuItem::onlyTrashed()->count(),
            ],
            'restaurants' => Restaurant::query()->orderBy('name')->get(['id', 'name'])->map(fn (Restaurant $restaurant) => ['id' => $restaurant->id, 'name' => $restaurant->name]),
        ]);
    }

    public function store(AdminMenuItemRequest $request): JsonResponse
    {
        Gate::authorize('create', MenuItem::class);
        $validated = $request->validated();
        $restaurant = Restaurant::query()->findOrFail($validated['restaurant_id']);

        $item = $restaurant->menuItems()->create(RestaurantRules::menuItemAttributes($validated));

        ActivityLog::record($request->user(), 'menu_item.created', "Added {$item->name} to the menu of {$restaurant->name}.", $restaurant);

        return (new MenuItemResource($item->load(['restaurant', 'category'])))
            ->additional(['message' => "{$item->name} has been added to {$restaurant->name}."])
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(AdminMenuItemRequest $request, int $id): MenuItemResource
    {
        $item = MenuItem::query()->findOrFail($id);
        Gate::authorize('update', $item);
        $validated = $request->validated();

        $item->fill(RestaurantRules::menuItemAttributes($validated));
        $item->restaurant()->associate(Restaurant::query()->findOrFail($validated['restaurant_id']));
        $changed = array_keys($item->getDirty());
        $item->save();

        ActivityLog::record($request->user(), 'menu_item.updated', "Updated {$item->name} on the menu of {$item->restaurant->name}.", $item->restaurant, ['changed' => $changed]);

        return (new MenuItemResource($item->load(['restaurant', 'category'])))->additional(['message' => "{$item->name} has been updated."]);
    }

    /**
     * Archive (soft delete) the dish; its click history is kept.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $item = MenuItem::query()->with('restaurant')->findOrFail($id);
        Gate::authorize('delete', $item);
        $item->delete();

        ActivityLog::record($request->user(), 'menu_item.archived', "Archived {$item->name} from the menu of {$item->restaurant?->name}.", $item->restaurant);

        return response()->json(['message' => "{$item->name} has been archived."]);
    }

    public function restore(Request $request, int $id): MenuItemResource
    {
        $item = MenuItem::onlyTrashed()->findOrFail($id);
        Gate::authorize('update', $item);

        abort_if($item->restaurant === null, Response::HTTP_CONFLICT, 'Restore the restaurant first; it is archived.');

        $item->restore();
        ActivityLog::record($request->user(), 'menu_item.restored', "Restored {$item->name} to the menu of {$item->restaurant->name}.", $item->restaurant);

        return (new MenuItemResource($item->load(['restaurant', 'category'])))->additional(['message' => "{$item->name} is back on the menu."]);
    }

    public function uploadImage(Request $request, ImageStore $images, int $id): MenuItemResource
    {
        $request->validate(RestaurantRules::image());
        $item = MenuItem::query()->findOrFail($id);
        Gate::authorize('update', $item);

        $item->forceFill(['image_path' => $images->replace($request->file('image'), 'menu-items', $item->image_path)])->save();

        return (new MenuItemResource($item->load(['restaurant', 'category'])))->additional(['message' => 'The dish photo has been updated.']);
    }

    public function deleteImage(ImageStore $images, int $id): MenuItemResource
    {
        $item = MenuItem::query()->findOrFail($id);
        Gate::authorize('update', $item);

        $images->delete($item->image_path);
        $item->forceFill(['image_path' => null])->save();

        return (new MenuItemResource($item->load(['restaurant', 'category'])))->additional(['message' => 'The dish photo has been removed.']);
    }
}
