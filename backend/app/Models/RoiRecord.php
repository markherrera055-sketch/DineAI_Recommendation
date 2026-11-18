<?php

namespace App\Models;

use Database\Factories\RoiRecordFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A restaurant owner's campaign cost and the benefit they attribute to DineAI for a period.
 *
 * ROI = (attributed benefit − campaign cost) ÷ campaign cost × 100
 *
 * `restaurant_id` is not fillable: records are created through `$restaurant->roiRecords()`.
 */
#[Fillable(['title', 'period_start', 'period_end', 'campaign_cost', 'attributed_benefit', 'notes'])]
class RoiRecord extends Model
{
    /** @use HasFactory<RoiRecordFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'campaign_cost' => 'decimal:2',
            'attributed_benefit' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Restaurant, $this>
     */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function netBenefit(): float
    {
        return round((float) $this->attributed_benefit - (float) $this->campaign_cost, 2);
    }

    /**
     * Null when there was no campaign cost to divide by.
     */
    public function roiPercentage(): ?float
    {
        $cost = (float) $this->campaign_cost;

        return $cost > 0 ? round($this->netBenefit() / $cost * 100, 2) : null;
    }
}
