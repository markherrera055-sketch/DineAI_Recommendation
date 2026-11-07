<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A food category managed by administrators, shared by personalization, restaurant
 * tagging, dish tagging, browsing filters and the Explore Map.
 */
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

    /**
     * Dishes tagged with this category.
     *
     * @return HasMany<MenuItem, $this>
     */
    public function menuItems(): HasMany
    {
        return $this->hasMany(MenuItem::class);
    }
}
