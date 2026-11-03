<?php

namespace App\Http\Controllers;

use App\Http\Requests\RecordInteractionRequest;
use App\Http\Resources\CustomerInteractionResource;
use App\Models\Restaurant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;

/**
 * Records customer engagement events that restaurant owners' analytics are counted from.
 */
class CustomerInteractionController extends Controller
{
    public function store(RecordInteractionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $restaurant = Restaurant::findListedOrFail($validated['restaurant_id']);

        $interaction = $restaurant->interactions()->make(Arr::except($validated, 'restaurant_id'));
        $interaction->user()->associate($request->user())->save();

        return (new CustomerInteractionResource($interaction))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }
}
