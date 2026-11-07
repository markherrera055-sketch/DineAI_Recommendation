<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreRestaurantOwnerRequest;
use App\Http\Resources\ActivityLogResource;
use App\Http\Resources\AdminUserResource;
use App\Http\Resources\UserPreferenceResource;
use App\Models\ActivityLog;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\AccountReview;
use App\Services\RestaurantManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Customer and restaurant owner accounts. Administrator accounts are never listed or changed here.
 */
class UserController extends Controller
{
    private const MANAGED_ROLES = [UserRole::Customer, UserRole::RestaurantOwner];

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'role' => ['required', Rule::in(array_map(fn (UserRole $role) => $role->value, self::MANAGED_ROLES))],
            'status' => ['nullable', Rule::enum(AccountStatus::class)],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $users = User::query()
            ->where('role', $filters['role'])
            ->with(['restaurant', 'preference'])
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $match) => $match
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")))
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return AdminUserResource::collection($users);
    }

    /**
     * One customer or owner account with its activity, for the account details view.
     */
    public function show(int $id): JsonResponse
    {
        $user = $this->findManaged($id)->load(['restaurant' => fn ($query) => $query->withTrashed(), 'preference.categories', 'approver']);
        $user->loadCount(['favoriteRestaurants', 'reviews', 'interactions']);

        $history = ActivityLog::query()
            ->where(fn (Builder $query) => $query->whereMorphedTo('subject', $user)->orWhere('actor_id', $user->id))
            ->with('actor')
            ->latest()
            ->latest('id')
            ->limit(15)
            ->get();

        return (new AdminUserResource($user))->additional([
            'details' => [
                'favorites_count' => $user->favorite_restaurants_count,
                'reviews_count' => $user->reviews_count,
                'interactions_count' => $user->interactions_count,
                'last_interaction_at' => $user->interactions()->latest('created_at')->value('created_at'),
                'preferences' => $user->preference ? new UserPreferenceResource($user->preference) : null,
                'restaurant' => $user->restaurant ? [
                    'id' => $user->restaurant->id,
                    'name' => $user->restaurant->name,
                    'status_label' => $user->restaurant->trashed() ? 'Archived' : $user->restaurant->status->label(),
                ] : null,
                'approved_at' => $user->approved_at?->toIso8601String(),
                'approved_by' => $user->approver?->name,
                'rejection_reason' => $user->rejection_reason,
            ],
            'history' => ActivityLogResource::collection($history),
        ])->response();
    }

    /**
     * Create a restaurant owner account and link it to an existing restaurant through
     * `restaurants.owner_id`. No restaurant record is created here: restaurants are added
     * under Restaurant Management, so there is never a duplicate. Both writes share one
     * transaction, so a failed assignment never leaves an orphan account behind.
     */
    public function storeOwner(StoreRestaurantOwnerRequest $request, AccountReview $accounts, RestaurantManager $restaurants): JsonResponse
    {
        $admin = $request->user();
        $validated = $request->validated();

        $owner = DB::transaction(function () use ($admin, $validated, $accounts, $restaurants): User {
            $owner = $accounts->createOwner($admin, $validated);
            $restaurants->assignOwner($admin, Restaurant::query()->findOrFail($validated['restaurant_id']), $owner->id);

            return $owner;
        });

        $owner->load(['restaurant', 'preference']);
        $message = $owner->isApproved()
            ? "{$owner->name}'s account has been created and linked to {$owner->restaurant?->name}."
            : "{$owner->name}'s inactive account has been created and linked to {$owner->restaurant?->name}. Reactivate it when they should be able to sign in.";

        return (new AdminUserResource($owner))
            ->additional(['message' => $message])
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function suspend(Request $request, AccountReview $review, int $id): JsonResponse
    {
        $user = $review->suspend($request->user(), $this->findManaged($id));

        return $this->respond($user, "{$user->name}'s account has been suspended.");
    }

    public function reactivate(Request $request, AccountReview $review, int $id): JsonResponse
    {
        $user = $review->reactivate($request->user(), $this->findManaged($id));

        return $this->respond($user, "{$user->name}'s account has been reactivated.");
    }

    private function findManaged(int $id): User
    {
        return User::query()->whereIn('role', self::MANAGED_ROLES)->findOrFail($id);
    }

    private function respond(User $user, string $message): JsonResponse
    {
        return (new AdminUserResource($user->load(['restaurant', 'preference'])))
            ->additional(['message' => $message])
            ->response();
    }
}
