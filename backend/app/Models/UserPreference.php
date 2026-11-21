<?php

namespace App\Models;

use App\Enums\BudgetRange;
use App\Enums\Municipality;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A customer's food personalization answers. Each user has at most one record.
 *
 * Customers may pick several budget ranges (`budget_ranges`) and municipalities
 * (`preferred_locations`). The single `budget_range` (the highest budget picked) and
 * `preferred_location` (the first municipality) are kept in step for analytics and
 * older readers; budgetRanges()/preferredLocations() fall back to them for rows saved
 * before multiple selection.
 */
#[Fillable(['budget_range', 'budget_ranges', 'preferred_location', 'preferred_locations', 'food_attributes', 'is_completed'])]
class UserPreference extends Model
{
    /**
     * The budget ranges picked, cheapest first.
     *
     * @return list<BudgetRange>
     */
    public function budgetRanges(): array
    {
        $values = $this->budget_ranges ?: ($this->budget_range ? [$this->budget_range->value] : []);
        $picked = array_map(fn ($value) => BudgetRange::tryFrom((string) $value), $values);

        return array_values(array_filter(BudgetRange::cases(), fn (BudgetRange $budget) => in_array($budget, $picked, true)));
    }

    /**
     * The municipalities picked, alphabetically (the order they are offered). Empty =
     * anywhere in the district.
     *
     * @return list<Municipality>
     */
    public function preferredLocations(): array
    {
        $values = $this->preferred_locations ?: ($this->preferred_location ? [$this->preferred_location->value] : []);
        $picked = array_map(fn ($value) => Municipality::tryFrom((string) $value), $values);
        $places = array_values(array_filter(Municipality::cases(), fn (Municipality $place) => in_array($place, $picked, true)));
        usort($places, fn (Municipality $a, Municipality $b) => $a->value <=> $b->value);

        return $places;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'budget_range' => BudgetRange::class,
            'budget_ranges' => 'array',
            'preferred_location' => Municipality::class,
            'preferred_locations' => 'array',
            'food_attributes' => 'array',
            'is_completed' => 'boolean',
            'behavior_learning_paused' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The food categories the customer selected.
     *
     * @return BelongsToMany<FoodCategory, $this>
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(FoodCategory::class, 'user_preferred_categories')->withTimestamps();
    }
}
