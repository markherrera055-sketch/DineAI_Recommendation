<?php

namespace App\Services;

use App\Enums\InteractionSource;
use App\Enums\InteractionType;
use App\Enums\Municipality;
use App\Models\CustomerInteraction;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\Recommendations\Behavior\BehaviorProfileUpdater;
use App\Services\Recommendations\Behavior\BehaviorSettings;
use App\Services\Recommendations\Behavior\SearchResolver;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * The one place customer interactions are stored, whether the server saw the action itself
 * (searches, favorites, reviews, location filters) or the frontend reported it.
 *
 * Only the action, the restaurant/dish/category/municipality it concerns and a trimmed
 * search text are kept — never anything else from the request. Each stored event:
 *
 *  - is skipped when it repeats one stored moments ago (same customer, type and subject
 *    within `dineai.behavior.dedupe_seconds`), or when its `client_event_id` was already
 *    stored for this customer (retries, double submissions);
 *  - snapshots the restaurant's municipality and the dish's food category;
 *  - immediately updates the customer's learned preference profile (BehaviorProfileUpdater),
 *    unless they paused learning: then it is stored without their user id, so restaurant
 *    totals still count it but nothing links it to them.
 */
class InteractionRecorder
{
    private const SEARCH_LENGTH = 150;

    private const LOCK_SECONDS = 5;

    public function __construct(
        private BehaviorProfileUpdater $profile,
        private BehaviorSettings $settings,
        private SearchResolver $searches,
        private Cache $cache,
    ) {}

    public function record(User $customer, InteractionType $type, ?Restaurant $restaurant = null, ?InteractionSource $source = null): ?CustomerInteraction
    {
        return $this->store($customer, ['type' => $type, 'source' => $source], $restaurant);
    }

    public function search(User $customer, string $query, InteractionSource $source): ?CustomerInteraction
    {
        $text = Str::lower(Str::limit(Str::squish($query), self::SEARCH_LENGTH, ''));

        if ($text === '') {
            return null;
        }

        $resolved = $this->searches->resolve($text);

        return $this->store($customer, [
            'type' => InteractionType::Search,
            'source' => $source,
            'search_query' => $text,
            'food_category_id' => $resolved['food_category_id'],
            'municipality' => $resolved['municipality']?->value,
        ]);
    }

    /**
     * The customer narrowed a restaurant list to one municipality (e.g. Browse's filter).
     */
    public function locationSearch(User $customer, Municipality $municipality, InteractionSource $source): ?CustomerInteraction
    {
        return $this->store($customer, [
            'type' => InteractionType::LocationSearch,
            'source' => $source,
            'municipality' => $municipality->value,
        ]);
    }

    /**
     * An event reported by the frontend, already validated (see RecordInteractionRequest).
     *
     * @param  array{type: InteractionType, source?: InteractionSource|null, menu_item?: MenuItem|null, municipality?: Municipality|null, client_event_id?: string|null}  $event
     */
    public function client(User $customer, array $event, ?Restaurant $restaurant): ?CustomerInteraction
    {
        $dish = $event['menu_item'] ?? null;

        return $this->store($customer, [
            'type' => $event['type'],
            'source' => $event['source'] ?? null,
            'menu_item_id' => $dish?->id,
            'food_category_id' => $dish?->food_category_id,
            'municipality' => ($event['municipality'] ?? null)?->value,
            'client_event_id' => $event['client_event_id'] ?? null,
        ], $restaurant);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return CustomerInteraction|null the stored event, or null when it was a duplicate
     */
    private function store(User $customer, array $attributes, ?Restaurant $restaurant = null): ?CustomerInteraction
    {
        $attributes['municipality'] ??= $restaurant?->municipality?->value;
        $paused = $this->learningPaused($customer);

        $interaction = new CustomerInteraction($attributes);
        $interaction->restaurant()->associate($restaurant);
        if (! $paused) {
            $interaction->user()->associate($customer);
        }

        if ($paused) {
            $interaction->client_event_id = null;
            $interaction->save();

            return $interaction;
        }

        $lock = $this->cache->lock('dineai:interaction:'.$this->fingerprint($customer, $interaction), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return null;
        }

        try {
            if ($this->isDuplicate($customer, $interaction)) {
                return null;
            }

            try {
                $interaction->save();
            } catch (UniqueConstraintViolationException) {
                return null;
            }
        } finally {
            $lock->release();
        }

        $this->profile->apply($interaction);

        return $interaction;
    }

    private function isDuplicate(User $customer, CustomerInteraction $interaction): bool
    {
        if ($interaction->client_event_id !== null
            && CustomerInteraction::query()->where('user_id', $customer->id)->where('client_event_id', $interaction->client_event_id)->exists()) {
            return true;
        }

        $window = $this->settings->dedupeSeconds($interaction->type);

        return CustomerInteraction::query()
            ->where('user_id', $customer->id)
            ->where('type', $interaction->type)
            ->where('created_at', '>=', now()->subSeconds($window))
            ->where(fn ($query) => $this->sameSubject($query, $interaction))
            ->exists();
    }

    /**
     * @param  Builder<CustomerInteraction>  $query
     */
    private function sameSubject($query, CustomerInteraction $interaction): void
    {
        foreach (['restaurant_id', 'menu_item_id', 'municipality', 'search_query'] as $column) {
            $value = $interaction->getAttribute($column);
            $value === null ? $query->whereNull($column) : $query->where($column, $value);
        }
    }

    private function fingerprint(User $customer, CustomerInteraction $interaction): string
    {
        return sha1(implode('|', [
            $customer->id,
            $interaction->type->value,
            $interaction->restaurant_id,
            $interaction->menu_item_id,
            $interaction->municipality,
            $interaction->search_query,
        ]));
    }

    private function learningPaused(User $customer): bool
    {
        if ($customer->relationLoaded('preference')) {
            return (bool) $customer->preference?->behavior_learning_paused;
        }

        return (bool) $customer->preference()->value('behavior_learning_paused');
    }
}
