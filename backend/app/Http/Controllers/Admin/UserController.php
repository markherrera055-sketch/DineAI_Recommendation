<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminUserResource;
use App\Models\User;
use App\Services\AccountReview;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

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
