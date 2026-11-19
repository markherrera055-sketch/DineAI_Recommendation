<?php

namespace App\Services\Recommendations;

use App\Enums\Municipality;
use App\Models\FoodCategory;
use App\Models\Restaurant;
use App\Support\Geo;

/**
 * Everything the recommendation engine knows about what a customer wants.
 *
 * Built from the saved onboarding preferences (see PreferenceRetriever), and optionally
 * narrowed for one request, e.g. by the chatbot ("seafood under ₱150 in Roxas").
 * Overrides never change the saved preferences.
 */
final readonly class PreferenceProfile
{
    /**
     * @param  list<int>  $categoryIds  preferred food categories
     * @param  array<int, string>  $categoryNames  names keyed by id, for explanations
     * @param  float|null  $maxPrice  most the customer pays for one dish; null = no limit
     * @param  string|null  $budgetLabel  e.g. "₱100–₱200", "₱100–₱200 or ₱201–₱300" or "under ₱150", for explanations
     * @param  list<Municipality>  $municipalities  preferred 2nd District municipalities; empty = anywhere
     * @param  array{latitude: float, longitude: float}|null  $origin  the customer's own location, if shared
     * @param  list<string>  $foodAttributes  FoodAttribute values
     * @param  list<int>  $learnedCategoryIds  categories of restaurants the customer saved or rated highly
     */
    public function __construct(
        public array $categoryIds = [],
        public array $categoryNames = [],
        public ?float $maxPrice = null,
        public ?string $budgetLabel = null,
        public array $municipalities = [],
        public ?array $origin = null,
        public array $foodAttributes = [],
        public array $learnedCategoryIds = [],
    ) {}

    public function hasBudget(): bool
    {
        return $this->budgetLabel !== null;
    }

    public function hasLocation(): bool
    {
        return $this->municipalities !== [] || $this->origin !== null;
    }

    public function prefersMunicipality(Municipality $municipality): bool
    {
        return in_array($municipality, $this->municipalities, true);
    }

    /**
     * The preferred municipality closest to the restaurant (its own, when preferred), or
     * null without preferred municipalities.
     */
    public function nearestMunicipality(Restaurant $restaurant): ?Municipality
    {
        if ($this->prefersMunicipality($restaurant->municipality)) {
            return $restaurant->municipality;
        }

        $pin = $restaurant->hasMapPin()
            ? ['latitude' => $restaurant->latitude, 'longitude' => $restaurant->longitude]
            : $restaurant->municipality->townCenter();

        return collect($this->municipalities)
            ->sortBy(fn (Municipality $place) => Geo::distanceKm($place->townCenter(), $pin))
            ->first();
    }

    /**
     * "Gloria", "Bansud or Gloria", or null for anywhere.
     */
    public function municipalityLabel(): ?string
    {
        return $this->municipalities === []
            ? null
            : RecommendationExplainer::list(array_map(fn (Municipality $place) => $place->label(), $this->municipalities), 'or');
    }

    public function isEmpty(): bool
    {
        return $this->categoryIds === []
            && ! $this->hasBudget()
            && ! $this->hasLocation()
            && $this->foodAttributes === []
            && $this->learnedCategoryIds === [];
    }

    /**
     * A copy with some values replaced for a single request. `municipality` narrows the
     * preferred municipalities to that one (null = anywhere).
     *
     * @param  array{categoryIds?: list<int>, maxPrice?: float|null, budgetLabel?: string|null, municipality?: Municipality|null, municipalities?: list<Municipality>, origin?: array{latitude: float, longitude: float}|null, foodAttributes?: list<string>}  $overrides
     */
    public function with(array $overrides): self
    {
        $categoryIds = $overrides['categoryIds'] ?? $this->categoryIds;
        $categoryNames = $this->categoryNames;

        $missingNames = array_diff($categoryIds, array_keys($categoryNames));
        if ($missingNames !== []) {
            $categoryNames += FoodCategory::query()->whereKey($missingNames)->pluck('name', 'id')->all();
        }

        return new self(
            categoryIds: array_values($categoryIds),
            categoryNames: $categoryNames,
            maxPrice: array_key_exists('maxPrice', $overrides) ? $overrides['maxPrice'] : $this->maxPrice,
            budgetLabel: array_key_exists('budgetLabel', $overrides) ? $overrides['budgetLabel'] : $this->budgetLabel,
            municipalities: match (true) {
                array_key_exists('municipalities', $overrides) => array_values($overrides['municipalities']),
                array_key_exists('municipality', $overrides) => $overrides['municipality'] === null ? [] : [$overrides['municipality']],
                default => $this->municipalities,
            },
            origin: array_key_exists('origin', $overrides) ? $overrides['origin'] : $this->origin,
            foodAttributes: $overrides['foodAttributes'] ?? $this->foodAttributes,
            learnedCategoryIds: $this->learnedCategoryIds,
        );
    }

    /**
     * A compact, non-identifying summary stored with each recommendation log.
     *
     * @return array<string, mixed>
     */
    public function toLog(): array
    {
        return [
            'categories' => $this->categoryIds,
            'max_price' => $this->maxPrice,
            'municipality' => ($this->municipalities[0] ?? null)?->value,
            'municipalities' => array_map(fn (Municipality $place) => $place->value, $this->municipalities),
            'used_device_location' => $this->origin !== null,
            'food_attributes' => $this->foodAttributes,
            'learned_categories' => $this->learnedCategoryIds,
        ];
    }
}
