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
 * One engagement event: a customer viewed a restaurant, clicked a dish, or opened
 * a recommendation. Events are append-only, so there is no `updated_at`.
 */
#[Fillable(['type', 'source', 'menu_item_id', 'search_query'])]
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
     * @return BelongsTo<MenuItem, $this>
     */
    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class)->withTrashed();
    }
}
