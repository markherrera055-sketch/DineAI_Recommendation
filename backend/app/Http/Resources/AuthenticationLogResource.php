<?php

namespace App\Http\Resources;

use App\Models\AuthenticationLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AuthenticationLog
 */
class AuthenticationLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event' => $this->event->value,
            'event_label' => $this->event->label(),
            'is_warning' => $this->event->isWarning(),
            'channel' => $this->channel,
            'email' => $this->email,
            'user' => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'role_label' => $this->user->role->label(),
            ] : null,
            'ip_address' => $this->ip_address,
            'user_agent' => $this->user_agent,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
