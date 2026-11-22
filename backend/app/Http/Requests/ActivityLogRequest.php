<?php

namespace App\Http\Requests;

use Illuminate\Database\Eloquent\Builder;

/**
 * Filters for the activity log: everything in LogListRequest plus `category`, the part of
 * the action before the dot (e.g. "restaurant" matches restaurant.created, restaurant.archived).
 * `search` matches the description and the actor's name or email.
 */
class ActivityLogRequest extends LogListRequest
{
    protected function filterRules(): array
    {
        return [
            'category' => ['nullable', 'string', 'max:32', 'regex:/^[a-z_]+$/'],
        ];
    }

    protected function applyFilters(Builder $query): void
    {
        if ($category = $this->validated('category')) {
            $query->where('action', 'like', addcslashes($category, '%_\\').'.%');
        }

        if ($like = $this->searchPattern()) {
            $query->where(fn (Builder $inner) => $inner
                ->where('description', 'like', $like)
                ->orWhereHas('actor', fn (Builder $actor) => $actor->where('name', 'like', $like)->orWhere('email', 'like', $like)));
        }
    }
}
