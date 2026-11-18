<?php

namespace App\Http\Resources;

use App\Models\RoiRecord;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin RoiRecord
 */
class RoiRecordResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'period_start' => $this->period_start->toDateString(),
            'period_end' => $this->period_end->toDateString(),
            'campaign_cost' => (float) $this->campaign_cost,
            'attributed_benefit' => (float) $this->attributed_benefit,
            'net_benefit' => $this->netBenefit(),
            'roi_percentage' => $this->roiPercentage(),
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
