<?php

namespace App\Models;

use App\Enums\AccountStatus;
use App\Enums\BudgetRange;
use App\Enums\Municipality;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * `owner_id` is not fillable: an owner's restaurant is created through `$user->restaurant()`.
 */
#[Fillable(['name', 'cuisine', 'description', 'municipality', 'address', 'contact_number', 'latitude', 'longitude'])]
class Restaurant extends Model
{
    /**
     * Bounding box of the 2nd District's municipal boundaries (NAMRIA/PSA),
     * padded by ~2 km so pins on the coast or outlying islands still count.
     * Coordinates outside it are treated as data-entry mistakes (e.g. swapped lat/lng).
     */
    public const DISTRICT_BOUNDS = [
        'south' => 12.19,
        'west' => 121.21,
        'north' => 13.14,
        'east' => 121.58,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'municipality' => Municipality::class,
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return HasMany<MenuItem, $this>
     */
    public function menuItems(): HasMany
    {
        return $this->hasMany(MenuItem::class);
    }

    /**
     * @return BelongsToMany<FoodCategory, $this>
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(FoodCategory::class)->withTimestamps();
    }

    /**
     * Restaurants customers may see: DineAI-managed listings, or owners an administrator approved.
     * Pending, rejected and suspended owners' restaurants stay hidden.
     *
     * @param  Builder<self>  $query
     */
    public function scopeListed(Builder $query): void
    {
        $query->where(fn (Builder $listed) => $listed
            ->whereNull('owner_id')
            ->orWhereHas('owner', fn (Builder $owner) => $owner->where('status', AccountStatus::Approved)));
    }

    /**
     * Listed restaurants in the 2nd District with a usable map pin.
     *
     * @param  Builder<self>  $query
     */
    public function scopeMappable(Builder $query): void
    {
        $bounds = self::DISTRICT_BOUNDS;

        $query
            ->listed()
            ->whereIn('municipality', Municipality::secondDistrictValues())
            ->whereBetween('latitude', [$bounds['south'], $bounds['north']])
            ->whereBetween('longitude', [$bounds['west'], $bounds['east']]);
    }

    /**
     * Restaurants serving at least one available dish within the budget.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithinBudget(Builder $query, BudgetRange $budget): void
    {
        $query->whereHas('menuItems', fn (Builder $items) => $items->available()->withinBudget($budget));
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeInCategory(Builder $query, string $slug): void
    {
        $query->whereHas('categories', fn (Builder $categories) => $categories->where('slug', $slug));
    }
}
