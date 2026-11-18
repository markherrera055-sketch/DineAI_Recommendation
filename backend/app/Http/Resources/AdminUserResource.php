<?php

namespace App\Http\Resources;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A customer or restaurant owner row on the administrator's account lists.
 *
 * @mixin User
 */
class AdminUserResource extends JsonResource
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
            'name' => $this->name,
            'email' => $this->email,
            'contact_number' => $this->contact_number,
            'role' => $this->role->value,
            'role_label' => $this->role->label(),
            'status' => $this->status->value,
            'status_label' => $this->statusLabel(),
            'restaurant_id' => $this->when($this->hasRole(UserRole::RestaurantOwner), fn () => $this->restaurant?->id),
            'restaurant_name' => $this->when($this->hasRole(UserRole::RestaurantOwner), fn () => $this->restaurant?->name),
            'preferences_completed' => $this->when($this->hasRole(UserRole::Customer), fn () => $this->hasCompletedPreferences()),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
