<?php

namespace App\Services\Recommendations\Behavior;

use App\Enums\BehaviorDimension;
use App\Enums\Municipality;
use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;

/**
 * A customer's learned profile in plain terms, for their own "What DineAI has learned"
 * view: the strongest subjects per dimension with a 0–100 strength. Only listed
 * restaurants and their available dishes are named.
 */
class LearnedPreferenceSummary
{
    public const PER_DIMENSION = 5;

    /**
     * @return array<string, list<array{key: string, name: string, strength: int, detail?: string}>>
     */
    public function describe(BehaviorProfile $profile): array
    {
        return [
            'categories' => $this->categories($profile),
            'dishes' => $this->dishes($profile),
            'restaurants' => $this->restaurants($profile),
            'municipalities' => $this->municipalities($profile),
        ];
    }

    /**
     * @return list<array{key: string, name: string, strength: int}>
     */
    private function categories(BehaviorProfile $profile): array
    {
        $keys = $profile->top(BehaviorDimension::Category, self::PER_DIMENSION);
        $names = FoodCategory::query()->whereKey($keys)->pluck('name', 'id');

        return $this->entries($profile, BehaviorDimension::Category, $keys, fn (string $key) => $names[(int) $key] ?? null);
    }

    /**
     * @return list<array{key: string, name: string, strength: int, detail?: string}>
     */
    private function dishes(BehaviorProfile $profile): array
    {
        $keys = array_slice(array_keys($profile->scores(BehaviorDimension::MenuItem)), 0, self::PER_DIMENSION * 2);
        $dishes = MenuItem::query()
            ->available()
            ->whereKey($keys)
            ->whereHas('restaurant', fn ($restaurants) => $restaurants->listed())
            ->with('restaurant:id,name')
            ->get(['id', 'name', 'restaurant_id'])
            ->keyBy('id');

        $entries = [];
        foreach ($keys as $key) {
            $dish = $dishes[(int) $key] ?? null;
            if ($dish === null) {
                continue;
            }
            $entries[] = [
                'key' => (string) $key,
                'name' => $dish->name,
                'strength' => $this->strength($profile, BehaviorDimension::MenuItem, (string) $key),
                'detail' => $dish->restaurant->name,
            ];
        }

        return array_slice($entries, 0, self::PER_DIMENSION);
    }

    /**
     * @return list<array{key: string, name: string, strength: int}>
     */
    private function restaurants(BehaviorProfile $profile): array
    {
        $keys = array_slice(array_keys($profile->scores(BehaviorDimension::Restaurant)), 0, self::PER_DIMENSION * 2);
        $names = Restaurant::query()->listed()->whereKey($keys)->pluck('name', 'id');

        return array_slice($this->entries($profile, BehaviorDimension::Restaurant, array_map('strval', $keys), fn (string $key) => $names[(int) $key] ?? null), 0, self::PER_DIMENSION);
    }

    /**
     * @return list<array{key: string, name: string, strength: int}>
     */
    private function municipalities(BehaviorProfile $profile): array
    {
        $keys = $profile->top(BehaviorDimension::Municipality, self::PER_DIMENSION);

        return $this->entries($profile, BehaviorDimension::Municipality, $keys, fn (string $key) => Municipality::tryFrom($key)?->label());
    }

    /**
     * @param  list<string>  $keys
     * @param  callable(string): (string|null)  $name
     * @return list<array{key: string, name: string, strength: int}>
     */
    private function entries(BehaviorProfile $profile, BehaviorDimension $dimension, array $keys, callable $name): array
    {
        $entries = [];
        foreach ($keys as $key) {
            $label = $name((string) $key);
            if ($label !== null) {
                $entries[] = ['key' => (string) $key, 'name' => $label, 'strength' => $this->strength($profile, $dimension, (string) $key)];
            }
        }

        return $entries;
    }

    private function strength(BehaviorProfile $profile, BehaviorDimension $dimension, string $key): int
    {
        return (int) round(100 * $profile->strength($dimension, $key));
    }
}
