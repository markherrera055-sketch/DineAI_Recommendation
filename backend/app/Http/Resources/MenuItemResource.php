<?php

namespace App\Http\Resources;

use App\Enums\FoodAttribute;
use App\Models\MenuItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MenuItem
 */
class MenuItemResource extends JsonResource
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
            'description' => $this->description,
            'price' => (float) $this->price,
            'is_available' => $this->is_available,
            'food_category_id' => $this->food_category_id,
            'category' => $this->whenLoaded('category', fn () => $this->category ? new FoodCategoryResource($this->category) : null),
            'food_attributes' => FoodAttribute::describe($this->food_attributes),
            'image_url' => $this->imageUrl(),
            'restaurant' => $this->whenLoaded('restaurant', fn () => [
                'id' => $this->restaurant->id,
                'name' => $this->restaurant->name,
            ]),
            'archived_at' => $this->when($this->deleted_at !== null, fn () => $this->deleted_at->toIso8601String()),
        ];
    }
}
