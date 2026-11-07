<?php

namespace App\Services;

use App\Enums\InteractionSource;
use App\Enums\InteractionType;
use App\Models\CustomerInteraction;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Server-side recording of customer actions (searches, favorites, reviews) used for
 * customer preference analysis. Only the action, restaurant and a trimmed search text
 * are kept — never anything else from the request.
 */
class InteractionRecorder
{
    private const SEARCH_LENGTH = 150;

    public function record(User $customer, InteractionType $type, ?Restaurant $restaurant = null, ?InteractionSource $source = null): CustomerInteraction
    {
        $interaction = new CustomerInteraction(['type' => $type, 'source' => $source]);
        $interaction->user()->associate($customer);
        $interaction->restaurant()->associate($restaurant);
        $interaction->save();

        return $interaction;
    }

    public function search(User $customer, string $query, InteractionSource $source): ?CustomerInteraction
    {
        $text = Str::limit(Str::squish($query), self::SEARCH_LENGTH, '');

        if ($text === '') {
            return null;
        }

        $interaction = new CustomerInteraction([
            'type' => InteractionType::Search,
            'source' => $source,
            'search_query' => Str::lower($text),
        ]);
        $interaction->user()->associate($customer)->save();

        return $interaction;
    }
}
