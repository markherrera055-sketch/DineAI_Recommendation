<?php

namespace App\Http\Resources;

use App\Enums\FoodAttribute;
use App\Services\Recommendations\DishRecommendation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A recommended dish with the restaurant serving it and why it was picked.
 *
 * `match` is the documented dish preference match from DishRecommender, never an
 * estimate made up for display.
 *
 * @property DishRecommendation $resource
 */
class DishRecommendationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $recommendation = $this->resource;
        $dish = $recommendation->dish;
        $restaurant = $recommendation->restaurant;
        $reviews = (int) ($restaurant->reviews_count ?? 0);

        return [
            'dish' => [
                'id' => $dish->id,
                'name' => $dish->name,
                'price' => (float) $dish->price,
                'category' => $dish->category?->name,
                'food_attributes' => FoodAttribute::describe($dish->food_attributes),
                'image_url' => $dish->imageUrl(),
            ],
            'restaurant' => [
                'id' => $restaurant->id,
                'name' => $restaurant->name,
                'municipality_label' => $restaurant->municipality->label(),
                'rating' => [
                    'average' => $reviews > 0 ? round((float) $restaurant->rating_average, 1) : null,
                    'count' => $reviews,
                ],
                'is_open_now' => $restaurant->isOpenNow(),
            ],
            'match' => $recommendation->match,
            'reasons' => $recommendation->reasons,
            'distance_km' => $recommendation->distanceKm,
            // Whether learned interests or similar customers' tastes were given as a reason.
            // Never scores, counts or anything identifying another customer.
            'personalization' => $this->when($recommendation->personalization !== null, fn () => [
                'learned_interest' => $recommendation->personalization->learnedReason !== null,
                'similar_customers' => $recommendation->personalization->collaborativeReason !== null,
            ]),
        ];
    }
}
