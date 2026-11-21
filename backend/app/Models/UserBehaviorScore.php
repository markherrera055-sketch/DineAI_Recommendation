<?php

namespace App\Models;

use App\Enums\BehaviorDimension;
use Database\Factories\UserBehaviorScoreFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One learned interest of a customer: how strongly their recent behaviour points at a food
 * category, dish, restaurant or municipality. `score` is decayed to `scored_at`; read it
 * through BehaviorProfileReader, which decays it to the present.
 */
#[Fillable(['dimension', 'subject_key'])]
class UserBehaviorScore extends Model
{
    /** @use HasFactory<UserBehaviorScoreFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'dimension' => BehaviorDimension::class,
            'score' => 'float',
            'positive_events' => 'integer',
            'negative_events' => 'integer',
            'last_event_at' => 'datetime',
            'scored_at' => 'datetime',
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
