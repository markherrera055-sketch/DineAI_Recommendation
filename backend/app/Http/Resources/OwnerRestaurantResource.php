<?php

namespace App\Http\Resources;

use App\Models\Restaurant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in owner's own restaurant, including every menu item (available or not).
 *
 * @mixin Restaurant
 */
class OwnerRestaurantResource extends JsonResource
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
            'description' => $this->description,
            'municipality' => $this->municipality->value,
            'municipality_label' => $this->municipality->label(),
            'address' => $this->address,
            'contact_number' => $this->contact_number,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'menu_items' => MenuItemResource::collection($this->whenLoaded('menuItems')),
        ];
    }
}
