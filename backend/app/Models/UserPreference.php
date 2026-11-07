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
 */
#[Fillable(['budget_range', 'preferred_location', 'food_attributes', 'is_completed'])]
class UserPreference extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'budget_range' => BudgetRange::class,
            'preferred_location' => Municipality::class,
            'food_attributes' => 'array',
            'is_completed' => 'boolean',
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
