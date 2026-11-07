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
            'role' => $this->role->value,
            'role_label' => $this->role->label(),
            'status' => $this->status->value,
            'status_label' => $this->statusLabel(),
            'preferences_completed' => $this->when(
                $this->hasRole(UserRole::Customer),
                fn () => $this->hasCompletedPreferences(),
            ),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
