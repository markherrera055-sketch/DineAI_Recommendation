<?php

namespace App\Enums;

/**
 * Dish attributes owners can tag on menu items and customers can prefer.
 *
 * They are factual descriptions of a dish, used for recommendation matching only.
 */
enum FoodAttribute: string
{
    case Spicy = 'spicy';
    case Vegetarian = 'vegetarian';
    case NoPork = 'no_pork';
    case ForSharing = 'for_sharing';
    case KidFriendly = 'kid_friendly';

    public function label(): string
    {
        return match ($this) {
            self::Spicy => 'Spicy',
            self::Vegetarian => 'Vegetarian',
            self::NoPork => 'No pork',
            self::ForSharing => 'Good for sharing',
            self::KidFriendly => 'Kid-friendly',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $attribute) => ['value' => $attribute->value, 'label' => $attribute->label()],
            self::cases(),
        );
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $attribute) => $attribute->value, self::cases());
    }

    /**
     * Labels for the given stored values, skipping any that are no longer defined.
     *
     * @param  list<string>|null  $values
     * @return list<array{value: string, label: string}>
     */
    public static function describe(?array $values): array
    {
        return collect($values ?? [])
            ->map(fn (string $value) => self::tryFrom($value))
            ->filter()
            ->map(fn (self $attribute) => ['value' => $attribute->value, 'label' => $attribute->label()])
            ->values()
            ->all();
    }
}
