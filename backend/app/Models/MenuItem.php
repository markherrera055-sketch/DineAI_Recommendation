<?php

namespace App\Models;

use App\Enums\BudgetRange;
use Database\Factories\MenuItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/**
 * A dish on a restaurant's menu. `restaurant_id` is not fillable: dishes are always
 * created through a restaurant, so they can't be moved by a crafted request.
 * Deleting a dish archives it (soft delete) so past interactions keep their reference.
 */
#[Fillable(['name', 'description', 'price', 'is_available', 'food_category_id', 'food_attributes'])]
class MenuItem extends Model
{
    /** @use HasFactory<MenuItemFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_available' => 'boolean',
            'food_attributes' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Restaurant, $this>
     */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    /**
     * @return BelongsTo<FoodCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(FoodCategory::class, 'food_category_id');
    }

    /**
     * @return HasMany<CustomerInteraction, $this>
     */
    public function interactions(): HasMany
    {
        return $this->hasMany(CustomerInteraction::class);
    }

    public function imageUrl(): ?string
    {
        return $this->image_path ? Storage::disk('public')->url($this->image_path) : null;
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeAvailable(Builder $query): void
    {
        $query->where('menu_items.is_available', true);
    }

    /**
     * Dishes priced inside the budget range. Ranges don't overlap, so a ₱200.50
     * dish falls in "₱201–₱300" and a ₱100 dish in "₱100–₱200".
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithinBudget(Builder $query, BudgetRange $budget): void
    {
        match ($budget) {
            BudgetRange::Below100 => $query->where('price', '<', 100),
            BudgetRange::From100To200 => $query->whereBetween('price', [100, 200]),
            BudgetRange::From201To300 => $query->where('price', '>', 200)->where('price', '<=', 300),
            BudgetRange::From301To500 => $query->where('price', '>', 300)->where('price', '<=', 500),
            BudgetRange::Above500 => $query->where('price', '>', 500),
        };
    }
}
