<?php

namespace App\Http\Resources;

use App\Models\Restaurant;
use App\Support\OpeningHours;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A listed restaurant's public page. Expects `categories` and the available `menuItems`
 * (with their category) to be loaded. Owner and moderation details are never exposed.
 *
 * @mixin Restaurant
 */
class RestaurantDetailsResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $prices = $this->menuItems->pluck('price')->map(fn ($price) => (float) $price);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'cuisine' => $this->cuisine,
            'description' => $this->description,
            'categories' => FoodCategoryResource::collection($this->categories),
            'municipality' => $this->municipality->value,
            'municipality_label' => $this->municipality->label(),
            'location' => $this->municipality->label().', Oriental Mindoro',
            'address' => $this->address,
            'contact_number' => $this->contact_number,
            'email' => $this->email,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'image_url' => $this->imageUrl(),
            'opening_hours' => OpeningHours::schedule($this->opening_hours),
            'has_opening_hours' => ! empty($this->opening_hours),
            'is_open_now' => $this->isOpenNow(),
            'price_range' => $prices->isEmpty() ? null : ['min' => $prices->min(), 'max' => $prices->max()],
            'rating' => $this->ratingSummary(),
            'favorites_count' => $this->favoritedBy()->count(),
            'is_favorite' => (bool) $request->user()?->favoriteRestaurants()->whereKey($this->id)->exists(),
            'menu' => MenuItemResource::collection($this->menuItems),
        ];
    }
}
