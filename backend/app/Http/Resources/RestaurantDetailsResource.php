<?php

namespace App\Http\Resources;

use App\Models\MenuItem;
use App\Models\Restaurant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A registered restaurant in the same shape as the sample restaurant details payload.
 * Fields DineAI doesn't record yet (badge, rating, match) are null rather than invented.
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
        return [
            'id' => $this->id,
            'name' => $this->name,
            'tags' => collect([$this->cuisine])
                ->merge($this->categories->pluck('name'))
                ->filter()
                ->unique()
                ->values(),
            'location' => $this->municipality->label().', Oriental Mindoro',
            'address' => $this->address,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'badge' => null,
            'rating' => null,
            'match' => null,
            'emoji' => null,
            'menu' => $this->menuItems->map(fn (MenuItem $item) => [
                'name' => $item->name,
                'price' => self::peso((float) $item->price),
            ]),
        ];
    }

    /** "₱150" for whole amounts, "₱85.50" otherwise. */
    private static function peso(float $amount): string
    {
        return '₱'.number_format($amount, fmod($amount, 1.0) === 0.0 ? 0 : 2);
    }
}
