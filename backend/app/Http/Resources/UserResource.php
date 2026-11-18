<?php

namespace App\Http\Resources;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * Only non-sensitive profile fields are exposed to the frontend.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'contact_number' => $this->contact_number,
            'role' => $this->role->value,
            'role_label' => $this->role->label(),
            'status' => $this->status->value,
            'status_label' => $this->statusLabel(),
            'preferences_completed' => $this->when(
                $this->hasRole(UserRole::Customer),
                fn () => $this->hasCompletedPreferences(),
            ),
            // The restaurant an administrator assigned to this owner (restaurants.owner_id),
            // so the frontend knows it from the moment the owner signs in.
            'restaurant' => $this->when(
                $this->hasRole(UserRole::RestaurantOwner),
                function () {
                    $restaurant = $this->restaurant()->withTrashed()->first();

                    return $restaurant ? [
                        'id' => $restaurant->id,
                        'name' => $restaurant->name,
                        'municipality_label' => $restaurant->municipality->label(),
                        'status' => $restaurant->status->value,
                        'is_archived' => $restaurant->trashed(),
                    ] : null;
                },
            ),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
