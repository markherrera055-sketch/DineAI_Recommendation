<?php

namespace App\Http\Resources;

use App\Models\MenuItem;
use App\Models\Restaurant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A restaurant pin for the Explore Map. Only public listing details are exposed.
 *
 * @mixin Restaurant
 */
class MapRestaurantResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'cuisine' => $this->cuisine,
            'municipality' => $this->municipality->value,
            'municipality_label' => $this->municipality->label(),
            'address' => $this->address,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'categories' => FoodCategoryResource::collection($this->whenLoaded('categories')),
            // Null until the restaurant lists at least one available dish.
            'price_range' => $this->min_price === null ? null : [
                'min' => (float) $this->min_price,
                'max' => (float) $this->max_price,
            ],
            'menu_highlights' => $this->whenLoaded('menuItems', fn () => $this->menuItems->map(fn (MenuItem $item) => [
                'name' => $item->name,
                'price' => (float) $item->price,
            ])),
        ];
    }
}
