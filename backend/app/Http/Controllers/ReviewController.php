<?php

namespace App\Http\Controllers;

use App\Enums\InteractionType;
use App\Http\Requests\SaveReviewRequest;
use App\Http\Resources\ReviewResource;
use App\Models\Restaurant;
use App\Services\InteractionRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Customer ratings and reviews of listed restaurants. Each customer has at most one
 * review per restaurant, always saved for the signed-in user, so nobody can change
 * another customer's review by changing an id.
 *
 * Reviews hidden by a moderator are left out of the list and the rating; their author
 * still sees their own review, marked as hidden.
 */
class ReviewController extends Controller
{
    private const PER_PAGE = 10;

    /**
     * The restaurant's visible reviews, newest first, with its rating summary and the customer's own review.
     *
     * Optional filters narrow the list only: `rating` (exact stars, 1-5), `min_rating`, and
     * `with_comment` (only reviews that have a written comment). The summary always covers every visible review.
     */
    public function index(Request $request, int $id): AnonymousResourceCollection
    {
        $restaurant = Restaurant::findListedOrFail($id);
        $filters = $request->validate([
            'rating' => ['nullable', 'integer', 'between:1,5'],
            'min_rating' => ['nullable', 'integer', 'between:1,5'],
            'with_comment' => ['nullable', 'boolean'],
        ]);
        $customer = $request->user();
        $myReview = $restaurant->reviews()->with('user')->where('user_id', $customer->id)->first();

        $reviews = $restaurant->visibleReviews()
            ->when($filters['rating'] ?? null, fn ($query, int $rating) => $query->where('rating', $rating))
            ->when($filters['min_rating'] ?? null, fn ($query, int $rating) => $query->where('rating', '>=', $rating))
            ->when($request->boolean('with_comment'), fn ($query) => $query->whereNotNull('comment')->where('comment', '!=', ''))
            ->with('user')
            ->withExists(['reports as reported_by_me' => fn ($reports) => $reports->where('user_id', $customer->id)])
            ->latest()
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return ReviewResource::collection($reviews)->additional([
            'summary' => $restaurant->ratingSummary(),
            'my_review' => $myReview ? new ReviewResource($myReview) : null,
        ]);
    }

    /**
     * Create the customer's review, or replace their rating and comment if they already reviewed.
     */
    public function update(SaveReviewRequest $request, InteractionRecorder $recorder, int $id): JsonResponse
    {
        $restaurant = Restaurant::findListedOrFail($id);
        $user = $request->user();

        $review = $restaurant->reviews()->where('user_id', $user->id)->first()
            ?? $restaurant->reviews()->make()->user()->associate($user);

        $review->fill($request->validated())->save();

        if ($review->wasRecentlyCreated) {
            $recorder->record($user, InteractionType::ReviewPosted, $restaurant);
        }

        return (new ReviewResource($review->load('user')))
            ->additional([
                'summary' => $restaurant->ratingSummary(),
                'message' => $review->wasRecentlyCreated ? 'Thank you! Your review has been posted.' : 'Your review has been updated.',
            ])
            ->response()
            ->setStatusCode($review->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $restaurant = Restaurant::findListedOrFail($id);

        $deleted = $restaurant->reviews()->where('user_id', $request->user()->id)->delete();

        abort_if($deleted === 0, Response::HTTP_NOT_FOUND, 'You have not reviewed this restaurant.');

        return response()->json([
            'summary' => $restaurant->ratingSummary(),
            'message' => 'Your review has been deleted.',
        ]);
    }
}
