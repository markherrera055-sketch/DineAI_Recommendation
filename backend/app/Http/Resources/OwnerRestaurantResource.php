<?php

namespace App\Http\Resources;

use App\Models\Restaurant;
use App\Support\OpeningHours;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The owner's own restaurant, including its listing status so the owner knows whether
 * customers can see it (and why not).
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
            'email' => $this->email,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'opening_hours' => $this->opening_hours,
            'opening_hours_schedule' => OpeningHours::schedule($this->opening_hours),
            'is_open_now' => $this->isOpenNow(),
            'image_url' => $this->imageUrl(),
            'status' => $this->status->value,
            'status_label' => $this->trashed() ? 'Archived' : $this->status->label(),
            'status_reason' => $this->status_reason,
            'is_archived' => $this->trashed(),
            'is_listed' => $this->isListed(),
            'categories' => FoodCategoryResource::collection($this->whenLoaded('categories')),
            'menu_items' => MenuItemResource::collection($this->whenLoaded('menuItems')),
        ];
    }
}
