<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * An audit trail entry shown on the administrator's Activity Logs page.
 */
#[Fillable(['actor_id', 'action', 'description', 'properties'])]
class ActivityLog extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'properties' => 'array',
        ];
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    public static function record(?User $actor, string $action, string $description, ?Model $subject = null, array $properties = []): self
    {
        $log = new self([
            'actor_id' => $actor?->id,
            'action' => $action,
            'description' => $description,
            'properties' => $properties ?: null,
        ]);
        $log->subject()->associate($subject);
        $log->save();

        return $log;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
