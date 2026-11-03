<?php

namespace App\Http\Resources;

use App\Models\Restaurant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Restaurant
 */
class AdminRestaurantResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $owner = $this->owner;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'municipality_label' => $this->municipality->label(),
            'address' => $this->address,
            'contact_number' => $this->contact_number,
            'owner' => $owner ? [
                'id' => $owner->id,
                'name' => $owner->name,
                'status' => $owner->status->value,
                'status_label' => $owner->statusLabel(),
            ] : null,
            // Mirrors Restaurant::scopeListed(): DineAI-managed, or the owner is approved.
            'is_listed' => $owner === null || $owner->isApproved(),
            'has_location' => $this->latitude !== null && $this->longitude !== null,
            'menu_items_count' => $this->menu_items_count,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
