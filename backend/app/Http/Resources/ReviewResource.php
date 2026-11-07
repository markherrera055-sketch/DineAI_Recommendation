<?php

namespace App\Http\Resources;

use App\Models\Review;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Moderation details are only shown to administrators, and to the author of a hidden
 * review so they know why it isn't public.
 *
 * @mixin Review
 */
class ReviewResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $isAdmin = (bool) $viewer?->isAdmin();
        $isMine = $viewer?->id === $this->user_id;

        return [
            'id' => $this->id,
            'rating' => $this->rating,
            'comment' => $this->comment,
            'reviewer' => $this->whenLoaded('user', fn () => [
                'id' => $this->when($isAdmin, $this->user->id),
                'name' => $this->user->name,
            ]),
            'is_mine' => $isMine,
            'is_hidden' => $this->when($isAdmin || $isMine, fn () => $this->isHidden()),
            'hidden_reason' => $this->when(($isAdmin || $isMine) && $this->isHidden(), fn () => $this->hidden_reason),
            'hidden_at' => $this->when($isAdmin && $this->isHidden(), fn () => $this->hidden_at?->toIso8601String()),
            'reported_by_me' => $this->when(isset($this->reported_by_me), fn () => (bool) $this->reported_by_me),
            'open_reports_count' => $this->when($isAdmin && isset($this->open_reports_count), fn () => (int) $this->open_reports_count),
            'reports' => $this->when($isAdmin && $this->relationLoaded('reports'), fn () => ReviewReportResource::collection($this->reports)),
            'restaurant' => $this->whenLoaded('restaurant', fn () => [
                'id' => $this->restaurant->id,
                'name' => $this->restaurant->name,
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
