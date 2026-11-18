<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * One recommendation list shown to a customer: where (`context`), the criteria used, and
 * the ranked results as `[{restaurant_id, match, rank_score, dish_ids}]`. Append-only.
 *
 * `dish_ids` (the dishes shown under each restaurant) has been recorded since the analytics
 * dashboard was added; older rows only have the restaurant.
 *
 * When a log is created, each restaurant and dish in `results` is also written to
 * `recommendation_log_items` / `recommendation_log_dishes`, so analytics can count
 * appearances with indexed SQL instead of decoding every log.
 */
#[Fillable(['context', 'criteria', 'results', 'results_count'])]
class RecommendationLog extends Model
{
    public const CONTEXT_DISCOVER = 'discover';

    public const CONTEXT_CHATBOT = 'chatbot';

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::created(fn (self $log) => $log->recordItems());
    }

    /**
     * Copy the results into the per-restaurant and per-dish tables.
     */
    private function recordItems(): void
    {
        $createdAt = $this->getAttributes()['created_at'] ?? now();
        $items = [];
        $dishes = [];

        foreach (array_values($this->results ?? []) as $position => $result) {
            $restaurantId = (int) ($result['restaurant_id'] ?? 0);
            $items[] = [
                'recommendation_log_id' => $this->id,
                'context' => $this->context,
                'restaurant_id' => $restaurantId,
                'position' => $position + 1,
                'has_dish_data' => array_key_exists('dish_ids', $result),
                'created_at' => $createdAt,
            ];

            foreach ((array) ($result['dish_ids'] ?? []) as $dishId) {
                $dishes[] = [
                    'recommendation_log_id' => $this->id,
                    'restaurant_id' => $restaurantId,
                    'menu_item_id' => (int) $dishId,
                    'created_at' => $createdAt,
                ];
            }
        }

        if ($items !== []) {
            DB::table('recommendation_log_items')->insert($items);
        }
        if ($dishes !== []) {
            DB::table('recommendation_log_dishes')->insert($dishes);
        }
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'criteria' => 'array',
            'results' => 'array',
            'results_count' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
