<?php

namespace App\Services\Chatbot;

use App\Enums\Municipality;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * What the assistant remembers within one conversation: the active search filters,
 * the restaurants it last showed, which one is "that restaurant", and the language.
 *
 * Only structured state is kept, never the raw message text (the chatbot does not
 * store what customers type). Restaurant and menu details are NOT cached here: only
 * IDs are kept, and every reply re-reads the live records, so new or edited
 * restaurants, prices and availability apply immediately.
 */
final class ConversationContext
{
    private const TTL_HOURS = 6;

    /** @var array<string, mixed> */
    public array $filters = [];

    public bool $activeSearch = false;

    /** @var list<int> restaurants shown most recently, in display order */
    public array $resultIds = [];

    /** @var list<int> every restaurant shown during this search (for "show me more") */
    public array $shownIds = [];

    public ?int $focusId = null;

    public ?string $pending = null;

    public ?string $language = null;

    public ?string $lastIntent = null;

    public int $turns = 0;

    private function __construct(private string $key) {}

    public static function for(User $user, string $conversationId): self
    {
        $context = new self('chatbot:conversation:'.$user->id.':'.hash('sha256', $conversationId));
        $stored = Cache::get($context->key);
        if (is_array($stored)) {
            foreach ($stored as $property => $value) {
                if (property_exists($context, $property) && $property !== 'key') {
                    $context->{$property} = $value;
                }
            }
        }

        return $context;
    }

    public static function forget(User $user, string $conversationId): void
    {
        Cache::forget('chatbot:conversation:'.$user->id.':'.hash('sha256', $conversationId));
    }

    public function save(): void
    {
        Cache::put($this->key, [
            'filters' => $this->filters,
            'activeSearch' => $this->activeSearch,
            'resultIds' => $this->resultIds,
            'shownIds' => array_slice($this->shownIds, -50),
            'focusId' => $this->focusId,
            'pending' => $this->pending,
            'language' => $this->language,
            'lastIntent' => $this->lastIntent,
            'turns' => $this->turns,
        ], now()->addHours(self::TTL_HOURS));
    }

    public function reset(): void
    {
        $this->filters = [];
        $this->activeSearch = false;
        $this->resultIds = [];
        $this->shownIds = [];
        $this->focusId = null;
        $this->pending = null;
    }

    /**
     * Merge a search message into the active filters.
     *
     * A fresh, self-contained request ("Recommend affordable chicken meals in Gloria")
     * starts a new search; a short refinement ("In Gloria.", "What about chicken?",
     * "Below 150 pesos.") changes only what it mentions. A new food or cuisine replaces
     * the previous one ("What about chicken?" after seafood), while dietary needs add up.
     */
    public function mergeSearch(ChatQuery $query): void
    {
        if ($this->startsNewSearch($query)) {
            $this->filters = [];
            $this->shownIds = [];
        }

        $f = $this->filters;
        if ($query->municipality !== null) {
            $f['municipality'] = $query->municipality->value;
            unset($f['near_me']);
        } elseif ($query->nearMe) {
            $f['near_me'] = true;
        }
        if ($query->maxPrice !== null) {
            $f['max_price'] = $query->maxPrice;
            $f['min_price'] = $query->minPrice;
            $f['budget_label'] = $query->budgetLabel;
            $f['assumed_budget'] = $query->assumedBudget;
        }
        if ($query->categoryIds !== [] || $query->keywords !== [] || $query->cuisines !== []) {
            $f['category_ids'] = $query->categoryIds;
            $f['category_names'] = $query->categoryNames;
            $f['keywords'] = $query->keywords;
            $f['cuisines'] = $query->cuisines;
        }
        if ($query->foodAttributes !== []) {
            $f['food_attributes'] = array_values(array_unique([...($f['food_attributes'] ?? []), ...$query->foodAttributes]));
        }
        if ($query->unsupportedDietary !== []) {
            $f['unsupported_dietary'] = array_values(array_unique([...($f['unsupported_dietary'] ?? []), ...$query->unsupportedDietary]));
        }
        if ($query->openNow) {
            $f['open_now'] = true;
        }
        if ($query->mealTime !== null) {
            $f['meal_time'] = $query->mealTime;
        }

        $this->filters = array_filter($f, fn ($value) => $value !== null && $value !== [] && $value !== false);
        $this->activeSearch = true;
        $this->pending = null;
    }

    private function startsNewSearch(ChatQuery $query): bool
    {
        if (! $this->activeSearch || $this->pending !== null) {
            return false;
        }

        // A full request that names the town ("Recommend restaurants in Gloria",
        // "Recommend affordable chicken meals in Gloria") starts over. Short follow-ups
        // ("In Gloria.", "Sa Roxas naman") and requests without a town ("I want chicken
        // meals") refine the current search instead.
        return $query->isSearch()
            && ! $query->shortFragment
            && $query->municipality !== null;
    }

    public function municipality(): ?Municipality
    {
        return isset($this->filters['municipality']) ? Municipality::tryFrom($this->filters['municipality']) : null;
    }

    public function hasFoodFilter(): bool
    {
        return ($this->filters['category_ids'] ?? []) !== [] || ($this->filters['keywords'] ?? []) !== []
            || ($this->filters['cuisines'] ?? []) !== [] || ($this->filters['food_attributes'] ?? []) !== [];
    }

    /**
     * @param  list<int>  $ids
     */
    public function remember(array $ids): void
    {
        $this->resultIds = array_values($ids);
        $this->shownIds = array_values(array_unique([...$this->shownIds, ...$ids]));
        $this->focusId = $ids[0] ?? $this->focusId;
    }
}
