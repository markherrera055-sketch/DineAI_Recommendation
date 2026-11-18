<?php

namespace App\Http\Resources;

use App\Enums\FoodAttribute;
use App\Models\UserPreference;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin UserPreference
 */
class UserPreferenceResource extends JsonResource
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
            'is_completed' => $this->is_completed,
            'budget_range' => $this->budget_range?->value,
            'budget_range_label' => $this->budget_range?->label(),
            'preferred_location' => $this->preferred_location?->value,
            'preferred_location_label' => $this->preferred_location?->label(),
            'food_attributes' => FoodAttribute::describe($this->food_attributes),
            'categories' => FoodCategoryResource::collection($this->whenLoaded('categories')),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
