<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One recommendation list shown to a customer: where (`context`), the criteria used, and
 * the ranked results as `[{restaurant_id, score, match}]`. Append-only.
 */
#[Fillable(['context', 'criteria', 'results', 'results_count'])]
class RecommendationLog extends Model
{
    public const CONTEXT_DISCOVER = 'discover';

    public const CONTEXT_CHATBOT = 'chatbot';

    public const UPDATED_AT = null;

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
