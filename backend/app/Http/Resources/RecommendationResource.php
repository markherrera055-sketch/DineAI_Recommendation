<?php

namespace App\Http\Resources;

use App\Models\MenuItem;
use App\Services\Recommendations\Recommendation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A ranked recommendation with its explanation and best-fitting dishes.
 *
 * `match` is the documented preference match from RecommendationScorer, never an
 * estimate made up for display.
 *
 * @property Recommendation $resource
 */
class RecommendationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $recommendation = $this->resource;
        $restaurant = $recommendation->restaurant;
        $prices = $restaurant->menuItems->pluck('price')->map(fn ($price) => (float) $price);

        $restaurant->setAttribute('min_price', $prices->min());
        $restaurant->setAttribute('max_price', $prices->max());

        return [
            'restaurant' => new RestaurantSummaryResource($restaurant),
            'match' => $recommendation->match,
            'reasons' => $recommendation->reasons,
            'distance_km' => $recommendation->distanceKm,
            'dishes' => $recommendation->dishes->map(fn (MenuItem $dish) => [
                'id' => $dish->id,
                'name' => $dish->name,
                'price' => (float) $dish->price,
                'category' => $dish->category?->name,
                'image_url' => $dish->imageUrl(),
            ])->values(),
            // Discover only (the chatbot's replies are unchanged): whether the customer's
            // learned interests or similar customers' tastes were given as a reason. Never
            // scores, counts or anything identifying another customer.
            'personalization' => $this->when($recommendation->personalization !== null, fn () => [
                'learned_interest' => $recommendation->personalization->learnedReason !== null,
                'similar_customers' => $recommendation->personalization->collaborativeReason !== null,
            ]),
        ];
    }
}
