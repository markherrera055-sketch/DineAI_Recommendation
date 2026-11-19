<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Municipality;
use App\Enums\RestaurantStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminRestaurantRequest;
use App\Http\Resources\ActivityLogResource;
use App\Http\Resources\AdminRestaurantResource;
use App\Models\ActivityLog;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\ImageStore;
use App\Services\RestaurantManager;
use App\Support\IncludeParameter;
use App\Support\RestaurantRules;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restaurant management for administrators: every restaurant, including suspended and
 * archived ones and listings that have no owner account.
 */
class RestaurantController extends Controller
{
    private const STATUS_FILTERS = ['active', 'suspended', 'archived', 'hidden'];

    /** Optional related data for `?include=` (see self::optionalRelations()). */
    private const INCLUDES = ['categories', 'menu_items'];

    /**
     * Restaurants, newest first. `?include=categories,menu_items` adds each restaurant's
     * food categories and current (non-archived) dishes; without it they are left out.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'municipality' => ['nullable', Rule::in(Municipality::secondDistrictValues())],
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(self::STATUS_FILTERS)],
        ]);
        $includes = IncludeParameter::parse($request, self::INCLUDES);

        $restaurants = Restaurant::query()
            ->withTrashed()
            ->with(['owner', ...self::optionalRelations($includes)])
            ->withCount(['menuItems', 'reviews', 'favoritedBy'])
            ->when($filters['municipality'] ?? null, fn (Builder $query, string $municipality) => $query->where('municipality', $municipality))
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $match) => $match
                ->where('name', 'like', "%{$search}%")
                ->orWhereHas('owner', fn (Builder $owner) => $owner->where('name', 'like', "%{$search}%"))))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => match ($status) {
                'archived' => $query->onlyTrashed(),
                'hidden' => $query->withoutTrashed()->where(fn (Builder $hidden) => $hidden
                    ->where('status', RestaurantStatus::Suspended)
                    ->orWhereHas('owner', fn (Builder $owner) => $owner->where('status', '!=', 'approved'))),
                default => $query->withoutTrashed()->where('status', $status),
            })
            ->latest()
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return AdminRestaurantResource::collection($restaurants)->additional([
            'counts' => [
                'all' => Restaurant::withTrashed()->count(),
                'active' => Restaurant::query()->where('status', RestaurantStatus::Active)->count(),
                'suspended' => Restaurant::query()->where('status', RestaurantStatus::Suspended)->count(),
                'archived' => Restaurant::onlyTrashed()->count(),
            ],
        ]);
    }

    /**
     * One restaurant with its recent history. Categories are always included;
     * `?include=menu_items` adds its current (non-archived) dishes.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $restaurant = $this->find($id)->load(self::optionalRelations(IncludeParameter::parse($request, self::INCLUDES)));

        $history = ActivityLog::query()
            ->whereMorphedTo('subject', $restaurant)
            ->with('actor')
            ->latest()
            ->latest('id')
            ->limit(20)
            ->get();

        return (new AdminRestaurantResource($restaurant))
            ->additional(['history' => ActivityLogResource::collection($history)])
            ->response();
    }

    public function store(AdminRestaurantRequest $request, RestaurantManager $manager): JsonResponse
    {
        $restaurant = $manager->create($request->user(), $request->validated());

        return (new AdminRestaurantResource($this->find($restaurant->id)))
            ->additional(['message' => "{$restaurant->name} has been added."])
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(AdminRestaurantRequest $request, RestaurantManager $manager, int $id): AdminRestaurantResource
    {
        $restaurant = $manager->update($request->user(), $this->find($id), $request->validated());

        return (new AdminRestaurantResource($this->find($restaurant->id)))
            ->additional(['message' => "{$restaurant->name} has been updated."]);
    }

    public function suspend(Request $request, RestaurantManager $manager, int $id): AdminRestaurantResource
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']], [
            'reason.required' => 'Please give a reason. The owner will see it.',
            'reason.min' => 'Please give a slightly longer reason.',
        ]);

        $restaurant = $manager->suspend($request->user(), $this->find($id), $validated['reason']);

        return $this->respond($restaurant, "{$restaurant->name} has been suspended and is hidden from customers.");
    }

    public function reactivate(Request $request, RestaurantManager $manager, int $id): AdminRestaurantResource
    {
        $restaurant = $manager->reactivate($request->user(), $this->find($id));

        return $this->respond($restaurant, "{$restaurant->name} is active again.");
    }

    public function destroy(Request $request, RestaurantManager $manager, int $id): AdminRestaurantResource
    {
        $restaurant = $manager->archive($request->user(), $this->find($id));

        return $this->respond($restaurant, "{$restaurant->name} has been archived. You can restore it at any time.");
    }

    public function restore(Request $request, RestaurantManager $manager, int $id): AdminRestaurantResource
    {
        $restaurant = $manager->restore($request->user(), $this->find($id));

        return $this->respond($restaurant, "{$restaurant->name} has been restored.");
    }

    public function assignOwner(Request $request, RestaurantManager $manager, int $id): AdminRestaurantResource
    {
        $validated = $request->validate(['owner_id' => ['present', 'nullable', 'integer']]);

        $restaurant = $manager->assignOwner($request->user(), $this->find($id), $validated['owner_id'] === null ? null : (int) $validated['owner_id']);

        return $this->respond($restaurant, $restaurant->owner ? "{$restaurant->owner->name} now owns {$restaurant->name}." : "{$restaurant->name} is now managed by DineAI.");
    }

    public function uploadImage(Request $request, ImageStore $images, int $id): AdminRestaurantResource
    {
        $request->validate(RestaurantRules::image());
        $restaurant = $this->find($id);

        $restaurant->forceFill(['image_path' => $images->replace($request->file('image'), 'restaurants', $restaurant->image_path)])->save();
        ActivityLog::record($request->user(), 'restaurant.image_updated', "Updated the photo of {$restaurant->name}.", $restaurant);

        return $this->respond($restaurant, 'The restaurant photo has been updated.');
    }

    public function deleteImage(Request $request, ImageStore $images, int $id): AdminRestaurantResource
    {
        $restaurant = $this->find($id);

        $images->delete($restaurant->image_path);
        $restaurant->forceFill(['image_path' => null])->save();

        return $this->respond($restaurant, 'The restaurant photo has been removed.');
    }

    /**
     * Restaurant owner accounts that don't have a restaurant yet, for the "assign owner" picker.
     */
    public function assignableOwners(): JsonResponse
    {
        $owners = User::query()
            ->withRole(UserRole::RestaurantOwner)
            ->whereDoesntHave('restaurant', fn (Builder $restaurant) => $restaurant->withTrashed())
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role', 'status']);

        return response()->json(['data' => $owners->map(fn (User $owner) => [
            'id' => $owner->id,
            'name' => $owner->name,
            'email' => $owner->email,
            'status' => $owner->status->value,
            'status_label' => $owner->statusLabel(),
        ])]);
    }

    /**
     * Restaurants without an owner account, for the "Assign Existing Restaurant" picker on
     * the new owner form. Archived restaurants are left out; restore them first.
     */
    public function assignable(): JsonResponse
    {
        $restaurants = Restaurant::query()
            ->whereNull('owner_id')
            ->orderBy('name')
            ->get(['id', 'name', 'municipality', 'address', 'status']);

        return response()->json(['data' => $restaurants->map(fn (Restaurant $restaurant) => [
            'id' => $restaurant->id,
            'name' => $restaurant->name,
            'municipality_label' => $restaurant->municipality->label(),
            'address' => $restaurant->address,
            'status' => $restaurant->status->value,
            'status_label' => $restaurant->status->label(),
        ])]);
    }

    private function find(int $id): Restaurant
    {
        return Restaurant::withTrashed()
            ->with(['owner', 'categories' => fn ($query) => $query->orderBy('food_categories.id')])
            ->withCount(['menuItems', 'reviews', 'favoritedBy'])
            ->findOrFail($id);
    }

    /**
     * Eager loads for the requested `?include=` names.
     *
     * @param  list<string>  $includes
     * @return array<string, Closure>
     */
    private static function optionalRelations(array $includes): array
    {
        $relations = [];

        foreach ($includes as $include) {
            match ($include) {
                'categories' => $relations['categories'] = fn ($query) => $query->orderBy('food_categories.id'),
                'menu_items' => $relations['menuItems'] = fn ($query) => $query->with('category')->orderBy('name')->orderBy('id'),
            };
        }

        return $relations;
    }

    private function respond(Restaurant $restaurant, string $message): AdminRestaurantResource
    {
        return (new AdminRestaurantResource($this->find($restaurant->id)))->additional(['message' => $message]);
    }
}
