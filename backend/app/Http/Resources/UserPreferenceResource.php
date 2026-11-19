<?php

namespace App\Http\Resources;

use App\Enums\BudgetRange;
use App\Enums\FoodAttribute;
use App\Enums\Municipality;
use App\Models\UserPreference;
use App\Services\Recommendations\RecommendationExplainer;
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
        $budgets = $this->resource->budgetRanges();
        $places = $this->resource->preferredLocations();

        return [
            'id' => $this->id,
            'is_completed' => $this->is_completed,
            // Every choice; the single fields below are the highest budget and first municipality.
            'budget_ranges' => array_map(fn (BudgetRange $budget) => ['value' => $budget->value, 'label' => $budget->label()], $budgets),
            'budget_range' => $this->budget_range?->value,
            'budget_range_label' => $budgets === [] ? null : RecommendationExplainer::list(array_map(fn (BudgetRange $budget) => $budget->label(), $budgets), 'or'),
            'preferred_locations' => array_map(fn (Municipality $place) => ['value' => $place->value, 'label' => $place->label()], $places),
            'preferred_location' => $this->preferred_location?->value,
            'preferred_location_label' => $places === [] ? null : RecommendationExplainer::list(array_map(fn (Municipality $place) => $place->label(), $places), 'or'),
            'food_attributes' => FoodAttribute::describe($this->food_attributes),
            'categories' => FoodCategoryResource::collection($this->whenLoaded('categories')),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
