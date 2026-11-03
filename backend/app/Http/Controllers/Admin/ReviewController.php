<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\ReviewResource;
use App\Models\ActivityLog;
use App\Models\Review;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Review moderation: administrators can find and remove reviews that break the rules.
 */
class ReviewController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'rating' => ['nullable', 'integer', Rule::in([1, 2, 3, 4, 5])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $reviews = Review::query()
            ->with(['user', 'restaurant'])
            ->when($filters['rating'] ?? null, fn (Builder $query, int $rating) => $query->where('rating', $rating))
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $match) => $match
                ->where('comment', 'like', "%{$search}%")
                ->orWhereHas('restaurant', fn (Builder $restaurant) => $restaurant->where('name', 'like', "%{$search}%"))
                ->orWhereHas('user', fn (Builder $user) => $user->where('name', 'like', "%{$search}%"))))
            ->latest()
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return ReviewResource::collection($reviews);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $review = Review::query()->with(['user', 'restaurant'])->findOrFail($id);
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
}
