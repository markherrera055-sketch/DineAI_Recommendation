<?php

namespace App\Http\Resources;

use App\Models\CustomerInteraction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CustomerInteraction
 */
class CustomerInteractionResource extends JsonResource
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
            'restaurant_id' => $this->restaurant_id,
            'menu_item_id' => $this->menu_item_id,
            'food_category_id' => $this->food_category_id,
            'municipality' => $this->municipality,
            'type' => $this->type->value,
            'source' => $this->source?->value,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
