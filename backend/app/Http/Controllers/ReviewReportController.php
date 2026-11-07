<?php

namespace App\Http\Controllers;

use App\Enums\ReviewReportReason;
use App\Models\Restaurant;
use App\Models\Review;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Customers flag another customer's review for an administrator to check.
 */
class ReviewReportController extends Controller
{
    public function store(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', Rule::enum(ReviewReportReason::class)],
            'details' => ['nullable', 'string', 'max:500'],
        ], [
            'reason.required' => 'Please choose why you are reporting this review.',
        ]);

        $customer = $request->user();
        $review = Review::query()->visible()->findOrFail($id);

        // The restaurant must still be listed, or the review isn't visible anywhere.
        Restaurant::findListedOrFail($review->restaurant_id);

        abort_if($review->user_id === $customer->id, Response::HTTP_UNPROCESSABLE_ENTITY, 'You can’t report your own review.');
        abort_if($review->reports()->where('user_id', $customer->id)->exists(), Response::HTTP_CONFLICT, 'You have already reported this review.');

        $report = $review->reports()->make($validated);
        $report->reporter()->associate($customer)->save();

        return response()->json([
            'message' => 'Thanks for letting us know. An administrator will review it.',
        ], Response::HTTP_CREATED);
    }
}
