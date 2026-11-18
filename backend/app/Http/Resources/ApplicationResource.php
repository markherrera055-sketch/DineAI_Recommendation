<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A restaurant owner's application: the owner, their restaurant and the review outcome.
 * Which administrator reviewed it is only shown to administrators.
 *
 * @mixin User
 */
class ApplicationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $restaurant = $this->restaurant;

        return [
            'id' => $this->id,
            'owner_name' => $this->name,
            'email' => $this->email,
            'contact_number' => $this->contact_number,
            'status' => $this->status->value,
            'status_label' => $this->statusLabel(),
            'submitted_at' => $this->created_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'approved_by' => $this->when(
                (bool) $request->user()?->isAdmin(),
                fn () => $this->approver ? ['id' => $this->approver->id, 'name' => $this->approver->name] : null,
            ),
            'rejection_reason' => $this->rejection_reason,
            'restaurant' => $restaurant ? [
                'id' => $restaurant->id,
                'name' => $restaurant->name,
                'description' => $restaurant->description,
                'address' => $restaurant->address,
                'municipality' => $restaurant->municipality->value,
                'municipality_label' => $restaurant->municipality->label(),
                'contact_number' => $restaurant->contact_number,
            ] : null,
        ];
    }
}
