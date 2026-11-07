<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['name', 'slug'])]
class FoodCategory extends Model
{
    /**
     * Customer preference records that include this category.
     *
     * @return BelongsToMany<UserPreference, $this>
     */
    public function userPreferences(): BelongsToMany
    {
        return $this->belongsToMany(UserPreference::class, 'user_preferred_categories')->withTimestamps();
    }

    /**
     * Restaurants that serve this category.
     *
     * @return BelongsToMany<Restaurant, $this>
     */
    public function restaurants(): BelongsToMany
    {
        return $this->belongsToMany(Restaurant::class)->withTimestamps();
    }
}
