<?php

namespace App\Http\Requests;

use App\Enums\AuthEvent;
use App\Models\AuthenticationLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/**
 * Filters for the authentication log: everything in LogListRequest plus `event`
 * (App\Enums\AuthEvent), `channel` (session, token or google) and `user_id`.
 * `search` matches the email address and the account's name.
 */
class AuthenticationLogRequest extends LogListRequest
{
    protected function filterRules(): array
    {
        return [
            'event' => ['nullable', Rule::enum(AuthEvent::class)],
            'channel' => ['nullable', Rule::in(AuthenticationLog::CHANNELS)],
            'user_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'event.enum' => 'Please choose one of the listed events.',
            'channel.in' => 'Please choose session, token or google.',
        ];
    }

    protected function applyFilters(Builder $query): void
    {
        $query
            ->when($this->validated('event'), fn (Builder $inner, string $event) => $inner->where('event', $event))
            ->when($this->validated('channel'), fn (Builder $inner, string $channel) => $inner->where('channel', $channel))
            ->when($this->validated('user_id'), fn (Builder $inner, int|string $userId) => $inner->where('user_id', (int) $userId))
            ->search($this->validated('search'));
    }
}
