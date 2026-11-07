<?php

namespace App\Services\Chatbot;

use App\Enums\Municipality;
use App\Models\MenuItem;
use App\Models\Restaurant;
use Illuminate\Support\Collection;

/**
 * What MessageInterpreter understood from one chat message.
 */
final readonly class ChatQuery
{
    public const INTENT_GREETING = 'greeting';

    public const INTENT_THANKS = 'thanks';

    public const INTENT_HELP = 'help';

    public const INTENT_HOURS = 'hours';

    public const INTENT_MENU = 'menu';

    public const INTENT_CONTACT = 'contact';

    public const INTENT_COMPARE = 'compare';

    public const INTENT_PRICE = 'price';

    public const INTENT_RECOMMEND = 'recommend';

    /**
     * @param  bool  $assumedBudget  the budget came from a word like "cheap", not a number
     * @param  list<int>  $categoryIds
     * @param  array<int, string>  $categoryNames
     * @param  list<string>  $foodAttributes
     * @param  Collection<int, Restaurant>  $restaurants  restaurants named in the message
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
    ) {}

    public function hasCriteria(): bool
    {
        return $this->maxPrice !== null
            || $this->municipality !== null
            || $this->nearMe
            || $this->openNow
            || $this->categoryIds !== []
            || $this->foodAttributes !== []
            || $this->keywords !== [];
    }
}
