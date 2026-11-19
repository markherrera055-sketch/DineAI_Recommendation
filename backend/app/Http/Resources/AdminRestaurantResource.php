<?php

namespace App\Http\Resources;

use App\Models\Restaurant;
use App\Support\OpeningHours;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A restaurant as administrators see it, including status and ownership.
 *
 * @mixin Restaurant
 */
class AdminRestaurantResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $owner = $this->owner;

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
            'image_url' => $this->imageUrl(),
            'status' => $this->status->value,
            'status_label' => $this->trashed() ? 'Archived' : $this->status->label(),
            'status_reason' => $this->status_reason,
            'is_archived' => $this->trashed(),
            'archived_at' => $this->deleted_at?->toIso8601String(),
            'owner' => $owner ? [
                'id' => $owner->id,
                'name' => $owner->name,
                'email' => $owner->email,
                'status' => $owner->status->value,
                'status_label' => $owner->statusLabel(),
            ] : null,
            'is_listed' => $this->isListed(),
            'has_location' => $this->hasMapPin(),
            'categories' => FoodCategoryResource::collection($this->whenLoaded('categories')),
            // Only with ?include=menu_items.
            'menu_items' => MenuItemResource::collection($this->whenLoaded('menuItems')),
            'menu_items_count' => $this->whenCounted('menuItems'),
            'reviews_count' => $this->whenCounted('reviews'),
            'favorites_count' => $this->whenCounted('favoritedBy'),
            'rating' => $this->when($request->routeIs('admin.restaurants.show', 'v1.admin.restaurants.show'), fn () => $this->ratingSummary()),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
