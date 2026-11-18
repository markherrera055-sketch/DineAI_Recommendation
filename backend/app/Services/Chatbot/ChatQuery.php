<?php

namespace App\Services\Chatbot;

use App\Enums\Municipality;
use App\Models\MenuItem;
use App\Models\Restaurant;
use Illuminate\Support\Collection;

/**
 * What the chatbot understood from one message.
 *
 * `intent` uses the 21 labels of the DineAI intent model (dineai-ml). When the AI
 * service is unavailable, MessageInterpreter's rules produce the same labels.
 * `intent` is "unknown" when the model's confidence was below its threshold.
 */
final readonly class ChatQuery
{
    public const INTENT_GREETING = 'greeting';

    public const INTENT_GOODBYE = 'goodbye';

    public const INTENT_THANKS = 'thanks';

    public const INTENT_GENERAL = 'general_conversation';

    public const INTENT_FOOD_RECOMMENDATION = 'food_recommendation';

    public const INTENT_RESTAURANT_SEARCH = 'restaurant_search';

    public const INTENT_FOOD_CATEGORY = 'food_category';

    public const INTENT_CUISINE = 'cuisine_preference';

    public const INTENT_BUDGET = 'budget_inquiry';

    public const INTENT_LOCATION = 'location_based_recommendation';

    public const INTENT_DIETARY = 'dietary_preference';

    public const INTENT_RESTAURANT_LOCATION = 'restaurant_location';

    public const INTENT_RESTAURANT_INFO = 'restaurant_information';

    public const INTENT_MENU = 'menu_inquiry';

    public const INTENT_PRICE = 'price_inquiry';

    public const INTENT_RATING = 'restaurant_rating';

    public const INTENT_COMPARISON = 'comparison';

    public const INTENT_FOLLOW_UP = 'follow_up_question';

    public const INTENT_CLARIFICATION = 'clarification';

    public const INTENT_FOOD_INFO = 'food_information';

    public const INTENT_FALLBACK = 'fallback';

    public const INTENT_UNKNOWN = 'unknown';

    /**
     * Intents whose message adds or changes a search filter.
     */
    public const SEARCH_INTENTS = [
        self::INTENT_FOOD_RECOMMENDATION, self::INTENT_RESTAURANT_SEARCH, self::INTENT_FOOD_CATEGORY,
        self::INTENT_CUISINE, self::INTENT_BUDGET, self::INTENT_LOCATION, self::INTENT_DIETARY,
    ];

    /**
     * @param  string  $analyzer  "model" (AI service) or "rules" (fallback)
     * @param  string|null  $modelIntent  the model's best guess, also when below the threshold
     * @param  string  $language  English, Tagalog or Taglish
     * @param  bool  $assumedBudget  the budget came from a word like "cheap", not a number
     * @param  list<int>  $categoryIds
     * @param  array<int, string>  $categoryNames
     * @param  list<string>  $foodAttributes  FoodAttribute values
     * @param  list<string>  $unsupportedDietary  preferences DineAI can't filter on (low_sugar, …)
     * @param  list<string>  $cuisines
     * @param  list<string>  $mentionedDishes  dish words recognised in the message (for food questions)
     * @param  Collection<int, Restaurant>  $restaurants  listed restaurants named in the message
     * @param  Collection<int, MenuItem>  $dishes  available dishes matching words in the message
     * @param  list<string>  $keywords  words that matched dishes
     * @param  list<string>  $unmatchedWords  food-like words that matched nothing
     */
    public function __construct(
        public string $intent,
        public ?float $maxPrice,
        public ?string $budgetLabel,
        public bool $assumedBudget,
        public ?Municipality $municipality,
        public ?string $outsideArea,
        public bool $nearMe,
        public bool $openNow,
        public array $categoryIds,
        public array $categoryNames,
        public array $foodAttributes,
        public Collection $restaurants,
        public Collection $dishes,
        public array $keywords,
        public array $unmatchedWords,
        public string $analyzer = 'rules',
        public ?string $modelIntent = null,
        public ?float $confidence = null,
        public string $language = 'English',
        public ?float $minPrice = null,
        public array $unsupportedDietary = [],
        public array $cuisines = [],
        public ?string $mealTime = null,
        public array $mentionedDishes = [],
        public bool $referencesPrevious = false,
        public bool $comparative = false,
        public bool $shortFragment = false,
    ) {}

    public function hasCriteria(): bool
    {
        return $this->maxPrice !== null
            || $this->municipality !== null
            || $this->nearMe
            || $this->openNow
            || $this->categoryIds !== []
            || $this->foodAttributes !== []
            || $this->cuisines !== []
            || $this->keywords !== [];
    }

    public function hasFoodCriteria(): bool
    {
        return $this->categoryIds !== [] || $this->keywords !== [] || $this->cuisines !== [] || $this->foodAttributes !== [];
    }

    public function isSearch(): bool
    {
        return in_array($this->intent, self::SEARCH_INTENTS, true);
    }

    /**
     * A copy with a different intent (routing decisions made with conversation context).
     */
    public function withIntent(string $intent): self
    {
        $values = get_object_vars($this);
        $values['intent'] = $intent;

        return new self(...$values);
    }
}
