<?php

namespace App\Models;

use App\Enums\BudgetRange;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'price', 'is_available'])]
class MenuItem extends Model
{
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
     * @return HasMany<CustomerInteraction, $this>
     */
    public function interactions(): HasMany
    {
        return $this->hasMany(CustomerInteraction::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeAvailable(Builder $query): void
    {
        $query->where('is_available', true);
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
