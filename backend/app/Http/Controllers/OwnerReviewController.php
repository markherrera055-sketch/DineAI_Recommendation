<?php

namespace App\Http\Controllers;

use App\Http\Resources\ReviewResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Customer reviews of the signed-in owner's restaurant. Read-only: owners can't edit or remove reviews.
 */
class OwnerReviewController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'rating' => ['nullable', 'integer', Rule::in([1, 2, 3, 4, 5])],
        ]);

        $restaurant = $request->user()->restaurant;

        abort_if($restaurant === null, Response::HTTP_CONFLICT, OwnerRestaurantController::NO_RESTAURANT);

        $reviews = $restaurant->visibleReviews()
            ->with('user')
            ->when($filters['rating'] ?? null, fn ($query, int $rating) => $query->where('rating', $rating))
            ->latest()
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return ReviewResource::collection($reviews)->additional(['summary' => $restaurant->ratingSummary()]);
    }
}
