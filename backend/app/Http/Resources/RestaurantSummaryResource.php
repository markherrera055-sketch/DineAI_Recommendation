<?php

namespace App\Http\Resources;

use App\Models\Restaurant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * A restaurant card for customer lists (browse, favorites, recommendations).
 * Only public listing details are exposed.
 *
 * Expects `min_price`/`max_price` and `reviews_count`/`rating_average` aggregates when
 * prices and ratings should be shown; without them those fields are null.
 *
 * @mixin Restaurant
 */
class RestaurantSummaryResource extends JsonResource
{
    private const DESCRIPTION_LENGTH = 140;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $reviews = (int) ($this->reviews_count ?? 0);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'cuisine' => $this->cuisine,
            'description' => $this->description ? Str::limit($this->description, self::DESCRIPTION_LENGTH) : null,
            'municipality' => $this->municipality->value,
            'municipality_label' => $this->municipality->label(),
            'address' => $this->address,
            'image_url' => $this->imageUrl(),
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'categories' => FoodCategoryResource::collection($this->whenLoaded('categories')),
            // Null until the restaurant lists at least one available dish.
            'price_range' => $this->min_price === null ? null : [
                'min' => (float) $this->min_price,
                'max' => (float) $this->max_price,
            ],
            'rating' => [
                'average' => $reviews > 0 ? round((float) $this->rating_average, 1) : null,
                'count' => $reviews,
            ],
            'is_open_now' => $this->isOpenNow(),
            'is_favorite' => $this->when(isset($this->is_favorite), fn () => (bool) $this->is_favorite),
        ];
    }
}
