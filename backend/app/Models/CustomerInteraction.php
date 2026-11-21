<?php

namespace App\Models;

use App\Enums\InteractionSource;
use App\Enums\InteractionType;
use Database\Factories\CustomerInteractionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One engagement event: a customer viewed a restaurant, clicked a dish, opened a
 * recommendation, searched, or explored a municipality. Events are append-only, so there
 * is no `updated_at`. Store them through App\Services\InteractionRecorder.
 *
 * `municipality` is a Municipality value (kept as a plain string, a snapshot taken when
 * the event happened); `food_category_id` is the dish's or the resolved search's category.
 */
#[Fillable(['type', 'source', 'menu_item_id', 'food_category_id', 'municipality', 'search_query', 'client_event_id'])]
class CustomerInteraction extends Model
{
    /** @use HasFactory<CustomerInteractionFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => InteractionType::class,
            'source' => InteractionSource::class,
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
     * @return BelongsTo<Restaurant, $this>
     */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class)->withTrashed();
    }

    /**
     * @return BelongsTo<FoodCategory, $this>
     */
    public function foodCategory(): BelongsTo
    {
        return $this->belongsTo(FoodCategory::class);
    }

    /**
     * @return BelongsTo<MenuItem, $this>
     */
    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class)->withTrashed();
    }
}
