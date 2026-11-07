<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\ReviewResource;
use App\Models\ActivityLog;
use App\Models\Review;
use App\Models\ReviewReport;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Review moderation. Hiding keeps the review (and its reports) for the audit trail but
 * removes it from public lists and ratings; removing deletes it. Every action is logged.
 */
class ReviewController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'rating' => ['nullable', 'integer', Rule::in([1, 2, 3, 4, 5])],
            'search' => ['nullable', 'string', 'max:100'],
            'visibility' => ['nullable', Rule::in(['visible', 'hidden'])],
            'reported' => ['nullable', 'boolean'],
        ]);

        $reviews = Review::query()
            ->with(['user', 'restaurant', 'reports' => fn ($reports) => $reports->with('reporter')->latest()])
            ->withCount(['reports as open_reports_count' => fn (Builder $reports) => $reports->open()])
            ->when($filters['rating'] ?? null, fn (Builder $query, int $rating) => $query->where('rating', $rating))
            ->when($filters['visibility'] ?? null, fn (Builder $query, string $visibility) => $visibility === 'hidden'
                ? $query->whereNotNull('hidden_at')
                : $query->whereNull('hidden_at'))
            ->when($request->boolean('reported'), fn (Builder $query) => $query->whereHas('reports', fn (Builder $reports) => $reports->open()))
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $match) => $match
                ->where('comment', 'like', "%{$search}%")
                ->orWhereHas('restaurant', fn (Builder $restaurant) => $restaurant->withTrashed()->where('name', 'like', "%{$search}%"))
                ->orWhereHas('user', fn (Builder $user) => $user->where('name', 'like', "%{$search}%"))))
            ->when($request->boolean('reported'), fn (Builder $query) => $query->orderByDesc('open_reports_count'))
            ->latest()
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return ReviewResource::collection($reviews)->additional([
            'counts' => [
                'all' => Review::query()->count(),
                'reported' => Review::query()->whereHas('reports', fn (Builder $reports) => $reports->open())->count(),
                'hidden' => Review::query()->whereNotNull('hidden_at')->count(),
            ],
        ]);
    }

    public function hide(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']], [
            'reason.required' => 'Please give a reason. The reviewer will see it.',
        ]);

        $review = $this->find($id);
        abort_if($review->isHidden(), Response::HTTP_CONFLICT, 'This review is already hidden.');
        $admin = $request->user();

        DB::transaction(function () use ($review, $admin, $validated) {
            $review->forceFill(['hidden_at' => now(), 'hidden_by' => $admin->id, 'hidden_reason' => $validated['reason']])->save();
            $this->resolveReports($review, $admin, ReviewReport::STATUS_RESOLVED);
            ActivityLog::record($admin, 'review.hidden', "Hid a {$review->rating}-star review by {$review->user->name} on {$review->restaurant->name}.", $review->restaurant, [
                'review_id' => $review->id,
                'reason' => $validated['reason'],
            ]);
        });

        return $this->respond($review, 'The review is now hidden from customers.');
    }

    public function unhide(Request $request, int $id): JsonResponse
    {
        $review = $this->find($id);
        abort_unless($review->isHidden(), Response::HTTP_CONFLICT, 'This review is not hidden.');

        $review->forceFill(['hidden_at' => null, 'hidden_by' => null, 'hidden_reason' => null])->save();
        ActivityLog::record($request->user(), 'review.unhidden', "Made a review by {$review->user->name} on {$review->restaurant->name} visible again.", $review->restaurant, ['review_id' => $review->id]);

        return $this->respond($review, 'The review is visible again.');
    }

    /**
     * Close the open reports without hiding the review.
     */
    public function dismissReports(Request $request, int $id): JsonResponse
    {
        $review = $this->find($id);
        $admin = $request->user();
        $dismissed = $this->resolveReports($review, $admin, ReviewReport::STATUS_DISMISSED);

        abort_if($dismissed === 0, Response::HTTP_CONFLICT, 'This review has no open reports.');

        ActivityLog::record($admin, 'review.reports_dismissed', "Dismissed {$dismissed} report(s) on a review by {$review->user->name}.", $review->restaurant, ['review_id' => $review->id]);

        return $this->respond($review, 'The reports have been dismissed. The review stays visible.');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $review = $this->find($id);
        $admin = $request->user();

        $review->delete();

        ActivityLog::record(
            $admin,
            'review.removed',
            "Removed a {$review->rating}-star review by {$review->user->name} from {$review->restaurant->name}.",
            $review->restaurant,
            ['rating' => $review->rating, 'reviewer_id' => $review->user_id],
        );

        return response()->json(['message' => 'The review has been removed.']);
    }

    private function find(int $id): Review
    {
        return Review::query()->with(['user', 'restaurant'])->findOrFail($id);
    }

    private function resolveReports(Review $review, User $admin, string $status): int
    {
        return $review->reports()->open()->update([
            'status' => $status,
            'resolved_by' => $admin->id,
            'resolved_at' => now(),
        ]);
    }

    private function respond(Review $review, string $message): JsonResponse
    {
        $review->load(['user', 'restaurant', 'reports' => fn ($reports) => $reports->with('reporter')->latest()])
            ->loadCount(['reports as open_reports_count' => fn (Builder $reports) => $reports->open()]);

        return (new ReviewResource($review))->additional(['message' => $message])->response();
    }
}
