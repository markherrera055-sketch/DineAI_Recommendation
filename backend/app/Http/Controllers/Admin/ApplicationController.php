<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\RejectApplicationRequest;
use App\Http\Resources\ActivityLogResource;
use App\Http\Resources\ApplicationResource;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\AccountReview;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Restaurant owner applications: every restaurant owner account and its review status.
 */
class ApplicationController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(AccountStatus::class)],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $applications = $this->owners()
            ->with(['restaurant', 'approver'])
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $match) => $match
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->orWhereHas('restaurant', fn (Builder $restaurant) => $restaurant->where('name', 'like', "%{$search}%"))))
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return ApplicationResource::collection($applications)->additional([
            'counts' => $this->owners()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $owner = $this->findOwner($id);

        $history = ActivityLog::query()
            ->whereMorphedTo('subject', $owner)
            ->with('actor')
            ->latest()
            ->limit(20)
            ->get();

        return (new ApplicationResource($owner))
            ->additional(['history' => ActivityLogResource::collection($history)])
            ->response();
    }

    public function approve(Request $request, AccountReview $review, int $id): JsonResponse
    {
        $owner = $review->approve($request->user(), $this->findOwner($id));

        return $this->respond($owner, 'The application has been approved. The owner can now open their restaurant dashboard.');
    }

    public function reject(RejectApplicationRequest $request, AccountReview $review, int $id): JsonResponse
    {
        $owner = $review->reject($request->user(), $this->findOwner($id), $request->validated('reason'));

        return $this->respond($owner, 'The application has been rejected. The owner will see your reason on their status page.');
    }

    /**
     * @return Builder<User>
     */
    private function owners(): Builder
    {
        return User::query()->withRole(UserRole::RestaurantOwner);
    }

    private function findOwner(int $id): User
    {
        return $this->owners()->with(['restaurant', 'approver'])->findOrFail($id);
    }

    private function respond(User $owner, string $message): JsonResponse
    {
        return (new ApplicationResource($owner->load(['restaurant', 'approver'])))
            ->additional(['message' => $message])
            ->response();
    }
}
