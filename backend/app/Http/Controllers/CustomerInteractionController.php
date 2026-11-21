<?php

namespace App\Http\Controllers;

use App\Enums\InteractionSource;
use App\Enums\InteractionType;
use App\Enums\Municipality;
use App\Http\Requests\RecordInteractionRequest;
use App\Http\Resources\CustomerInteractionResource;
use App\Models\Restaurant;
use App\Services\InteractionRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Records customer engagement events reported by the frontend. Restaurant owners'
 * analytics are counted from them, and they update the customer's learned preferences.
 */
class CustomerInteractionController extends Controller
{
    /**
     * 201 with the stored event, or 200 with `data: null` when it repeated one stored
     * moments ago (or reused a `client_event_id`) and so was not stored again.
     */
    public function store(RecordInteractionRequest $request, InteractionRecorder $recorder): JsonResponse
    {
        $validated = $request->validated();
        $restaurant = isset($validated['restaurant_id']) ? Restaurant::findListedOrFail((int) $validated['restaurant_id']) : null;
        $dish = isset($validated['menu_item_id']) ? $restaurant?->menuItems()->find((int) $validated['menu_item_id']) : null;

        $interaction = $recorder->client($request->user(), [
            'type' => InteractionType::from($validated['type']),
            'source' => isset($validated['source']) ? InteractionSource::from($validated['source']) : null,
            'menu_item' => $dish,
            'municipality' => isset($validated['municipality']) ? Municipality::from($validated['municipality']) : null,
            'client_event_id' => $validated['client_event_id'] ?? null,
        ], $restaurant);

        if ($interaction === null) {
            return response()->json(['data' => null, 'meta' => ['recorded' => false, 'reason' => 'duplicate']]);
        }

        return (new CustomerInteractionResource($interaction))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }
}
