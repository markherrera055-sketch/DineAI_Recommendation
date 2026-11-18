<?php

namespace App\Services\Chatbot;

use App\Enums\Municipality;
use App\Http\Resources\RecommendationResource;
use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\RecommendationLog;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\Recommendations\PreferenceProfile;
use App\Services\Recommendations\PreferenceRetriever;
use App\Services\Recommendations\Recommendation;
use App\Services\Recommendations\RecommendationEngine;
use App\Services\Recommendations\RecommendationExplainer;
use App\Services\Recommendations\RecommendationRecorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The DineAI conversational food assistant.
 *
 *   message → AI service (intent, entities, language) or rule fallback
 *           → conversation context (active filters, last results, "that restaurant")
 *           → live database answer (RecommendationEngine, restaurant and menu records)
 *           → reply worded in the customer's language (ReplyWriter)
 *
 * Every restaurant, dish, price, rating, address and hour in a reply is read from the
 * database at the moment of the request, so restaurants and menu items added or edited
 * through the management pages are reflected immediately, with no retraining. When
 * something isn't stored, the reply says so. Raw messages are never stored; only the
 * understood criteria are logged with the recommendations shown.
 */
class ChatbotService
{
    private const RECOMMENDATIONS = 3;

    private const CANDIDATES = 20;

    private const PORK_WORDS = '/\b(pork|baboy|liempo|lechon|sisig|bacon|ham|longganisa|tocino|chicharon|pata)\b/iu';

    private const MEAT_WORDS = '/\b(pork|baboy|chicken|manok|beef|baka|liempo|lechon|sisig|bacon|ham|tapa|longganisa|tocino|adobo|fish|isda|shrimp|hipon)\b/iu';

    public function __construct(
        private MessageInterpreter $interpreter,
        private PreferenceRetriever $preferences,
        private RecommendationEngine $engine,
        private RecommendationRecorder $recorder,
        private IntentAnalyzer $ai,
        private RestaurantAnswers $answers,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function reply(User $customer, string $message, string $conversationId = 'default'): array
    {
        $started = microtime(true);
        $analysis = $this->ai->analyze($message, $conversationId);
        $query = $this->interpreter->interpret($message, $analysis);
        $context = ConversationContext::for($customer, $conversationId);
        $context->turns++;

        $language = $this->language($query, $context);
        $writer = ReplyWriter::forLanguage($language, $message.'|'.$context->turns);
        $query = $this->route($query, $context, $message);
        $saved = $this->preferences->forCustomer($customer);

        $answer = match ($query->intent) {
            ChatQuery::INTENT_GREETING => $this->greet($customer, $context, $writer),
            ChatQuery::INTENT_GOODBYE => $this->goodbye($context, $writer),
            ChatQuery::INTENT_THANKS => ['reply' => $writer->say('thanks')],
            ChatQuery::INTENT_GENERAL => $this->general($message, $writer),
            ChatQuery::INTENT_CLARIFICATION => $this->clarify($message, $context, $writer),
            ChatQuery::INTENT_FALLBACK => ['reply' => $writer->say('fallback')],
            ChatQuery::INTENT_FOOD_INFO => $this->answers->foodInformation($query, $message, $writer),
            ChatQuery::INTENT_COMPARISON => $this->compare($query, $message, $context, $writer),
            ChatQuery::INTENT_RATING => $this->rating($query, $context, $writer),
            ChatQuery::INTENT_RESTAURANT_LOCATION => $this->aboutTarget($query, $context, $writer, 'location', $message),
            ChatQuery::INTENT_RESTAURANT_INFO => $this->aboutTarget($query, $context, $writer, 'information', $message),
            ChatQuery::INTENT_MENU => $this->aboutTarget($query, $context, $writer, 'menu', $message),
            ChatQuery::INTENT_PRICE => $this->price($query, $context, $writer),
            ChatQuery::INTENT_FOLLOW_UP => $this->followUp($customer, $query, $message, $context, $saved, $writer),
            'outside_area' => ['reply' => $writer->say('outside_area', ['area' => $query->outsideArea]), 'suggestions' => $this->townSuggestions($writer)],
            ChatQuery::INTENT_UNKNOWN => ['reply' => $writer->say('unknown')],
            default => $this->search($customer, $query, $context, $saved, $writer),
        };

        $context->language = $language;
        $context->lastIntent = $query->intent;
        $context->save();

        return [
            'conversation_id' => $conversationId,
            'reply' => $answer['reply'],
            'intent' => $query->intent,
            'language' => $language,
            'recommendations' => $answer['recommendations'] ?? [],
            'dishes' => $answer['dishes'] ?? [],
            'comparison' => $answer['comparison'] ?? [],
            'restaurant' => $answer['restaurant'] ?? null,
            'understood' => $this->understood($query),
            'context' => ['active' => $context->activeSearch, 'summary' => $context->activeSearch ? $writer->criteria($context->filters) : null],
            'suggestions' => $answer['suggestions'] ?? $this->followUps($context, $writer),
            'meta' => ['analyzer' => $query->analyzer, 'response_ms' => (int) round((microtime(true) - $started) * 1000)],
        ];
    }

    // ------------------------------------------------------------------ routing

    private function language(ChatQuery $query, ConversationContext $context): string
    {
        // A bare "Gloria." or "Below 150" carries no language; keep the conversation's.
        if ($query->language === 'English' && $query->shortFragment && $context->language !== null) {
            return $context->language;
        }

        return $query->language;
    }

    /**
     * Decisions that need the conversation, not just the message.
     */
    private function route(ChatQuery $query, ConversationContext $context, string $message): ChatQuery
    {
        if (preg_match('/\b(start over|new search|bagong search|ulitin natin|reset)\b/iu', $message)) {
            $context->reset();
        }

        if ($query->outsideArea !== null && $query->municipality === null
            && ($query->isSearch() || $query->intent === ChatQuery::INTENT_UNKNOWN)) {
            return $query->withIntent('outside_area');
        }

        // "Which one is cheaper?" right after recommendations compares those results.
        if ($query->comparative && $context->resultIds !== [] && $query->restaurants->isEmpty()
            && ($query->maxPrice === null || $query->assumedBudget)
            && in_array($query->intent, [ChatQuery::INTENT_UNKNOWN, ChatQuery::INTENT_BUDGET, ChatQuery::INTENT_COMPARISON, ChatQuery::INTENT_FOLLOW_UP, ChatQuery::INTENT_PRICE, ChatQuery::INTENT_RESTAURANT_SEARCH], true)) {
            return $query->withIntent(ChatQuery::INTENT_COMPARISON);
        }

        // The answer to "Which municipality?" is a refinement, whatever the model guessed.
        if ($context->pending === 'municipality' && $query->municipality !== null && ! $query->isSearch()
            && ! in_array($query->intent, [ChatQuery::INTENT_FALLBACK, ChatQuery::INTENT_RESTAURANT_LOCATION], true)) {
            return $query->withIntent(ChatQuery::INTENT_LOCATION);
        }

        if ($query->intent === ChatQuery::INTENT_UNKNOWN) {
            $query = match (true) {
                $query->hasCriteria() => $query->withIntent($query->municipality !== null ? ChatQuery::INTENT_LOCATION : ChatQuery::INTENT_RESTAURANT_SEARCH),
                $query->restaurants->isNotEmpty() => $query->withIntent(ChatQuery::INTENT_RESTAURANT_INFO),
                $query->referencesPrevious && $context->resultIds !== [] => $query->withIntent(ChatQuery::INTENT_FOLLOW_UP),
                $query->mentionedDishes !== [] => $query->withIntent(ChatQuery::INTENT_FOOD_INFO),
                default => $query,
            };
        }

        // "May chicken ba sa Bansud Diner?" asks about that restaurant's menu. As a search it
        // would ignore the name, or inherit the previous search's town and budget.
        if ($query->isSearch() && $query->restaurants->isNotEmpty() && $query->municipality === null
            && ! $query->nearMe && ! $query->comparative) {
            return $query->withIntent(ChatQuery::INTENT_MENU);
        }

        return $query;
    }

    // ------------------------------------------------------------------ conversation

    /**
     * @return array<string, mixed>
     */
    private function greet(User $customer, ConversationContext $context, ReplyWriter $writer): array
    {
        $name = ' '.explode(' ', trim($customer->name))[0];

        return $context->activeSearch
            ? ['reply' => $writer->say('greet_again', ['name' => $name, 'criteria' => $writer->criteria($context->filters)])]
            : ['reply' => $writer->say('greet', ['name' => $name])];
    }

    /**
     * @return array<string, mixed>
     */
    private function goodbye(ConversationContext $context, ReplyWriter $writer): array
    {
        $context->reset();

        return ['reply' => $writer->say('goodbye'), 'suggestions' => []];
    }

    /**
     * @return array<string, mixed>
     */
    private function general(string $message, ReplyWriter $writer): array
    {
        $topic = match (true) {
            (bool) preg_match('/\b(free|libre|bayad|cost to use)\b/iu', $message) => 'free',
            (bool) preg_match('/\b(how do you (pick|choose|recommend|decide)|how does (this|dineai|it) work|how do you work|paano ka (pumipili|gumagana)|paano gumagana|data|info|impormasyon)\b/iu', $message) => 'how',
            (bool) preg_match('/\b(what can you do|help|kaya mong gawin|pwede mong gawin|what can i ask|use (this|you)|gamitin)\b/iu', $message) => 'help',
            (bool) preg_match('/\b(who|what) are you\b|\b(sino ka|bot ka|robot|ai ka|tao ka|your name|pangalan mo|chatbot)\b/iu', $message) => 'identity',
            default => 'smalltalk',
        };

        return ['reply' => $writer->general($topic)];
    }

    /**
     * @return array<string, mixed>
     */
    private function clarify(string $message, ConversationContext $context, ReplyWriter $writer): array
    {
        $terms = [
            '/assumed budget|affordable|mura/iu' => [
                'en' => 'When you say “cheap” or “affordable” without an amount, I look for dishes ₱'.number_format(MessageInterpreter::CHEAP_LIMIT).' or less. Give me a number (like “under ₱200”) to change it.',
                'tl' => 'Kapag sinabi mong “mura” nang walang halaga, hinahanap ko ang mga ulam na ₱'.number_format(MessageInterpreter::CHEAP_LIMIT).' pababa. Magbigay ng halaga (hal. “hanggang ₱200”) para baguhin.',
            ],
            '/match|score/iu' => [
                'en' => 'The match percentage shows how well a restaurant fits the food categories, budget, location and dish preferences you saved. It is calculated, not guessed.',
                'tl' => 'Ang match percentage ay kung gaano kasakto ang kainan sa mga pagkain, budget, lokasyon at preference na sinave mo.',
            ],
            '/2nd district|district|distrito/iu' => [
                'en' => 'DineAI covers the 2nd District of Oriental Mindoro: Bansud, Bongabong, Bulalacao, Gloria, Mansalay, Pinamalayan and Roxas.',
                'tl' => 'Sakop ng DineAI ang ikalawang distrito ng Oriental Mindoro: Bansud, Bongabong, Bulalacao, Gloria, Mansalay, Pinamalayan at Roxas.',
            ],
            '/rating|stars?/iu' => [
                'en' => 'Ratings are the average of 1–5 star reviews written by DineAI customers. Restaurants without reviews show “not rated yet”.',
                'tl' => 'Ang rating ay average ng 1–5 star na review ng mga customer ng DineAI. Kapag walang review, “not rated yet” ang makikita.',
            ],
        ];
        foreach ($terms as $pattern => $text) {
            if (preg_match($pattern, $message)) {
                return ['reply' => $writer->lang() === 'tl' ? $text['tl'] : $text['en']];
            }
        }

        return $context->activeSearch
            ? ['reply' => $writer->say('clarify_state', ['criteria' => $writer->criteria($context->filters)])]
            : ['reply' => $writer->say('clarify_generic')];
    }

    // ------------------------------------------------------------------ search

    /**
     * @return array<string, mixed>
     */
    private function search(User $customer, ChatQuery $query, ConversationContext $context, PreferenceProfile $saved, ReplyWriter $writer): array
    {
        $refining = $context->activeSearch || $context->pending !== null;
        $context->mergeSearch($query);
        $filters = $context->filters;

        // A vague request with no town (and none saved): ask, as a person would.
        $hasPlace = isset($filters['municipality']) || ($filters['near_me'] ?? false) || $saved->hasLocation();
        if (! $hasPlace && ! $context->hasFoodFilter()
            && in_array($query->intent, [ChatQuery::INTENT_RESTAURANT_SEARCH, ChatQuery::INTENT_FOOD_RECOMMENDATION, ChatQuery::INTENT_BUDGET], true)) {
            $context->pending = 'municipality';

            return ['reply' => $writer->say('ask_municipality'), 'suggestions' => $this->townSuggestions($writer)];
        }

        $usesSaved = $this->onlySavedPreferences($filters);
        [$results, $relaxed] = $this->findRecommendations($usesSaved ? $saved : $this->profileFor($filters, $saved), $filters);

        if ($results->isNotEmpty()) {
            $this->recorder->record($customer, RecommendationLog::CONTEXT_CHATBOT, $usesSaved ? $saved : $this->profileFor($filters, $saved), $results);
        }
        $context->resultIds = [];
        $context->remember($results->map(fn (Recommendation $r) => $r->restaurant->id)->all());

        return [
            'reply' => $this->recommendationText($results, $filters, $relaxed, $usesSaved, $refining, $saved, $query, $writer),
            'recommendations' => RecommendationResource::collection($results)->resolve(),
        ];
    }

    /**
     * Run the engine with the conversation's filters, keep restaurants that actually
     * serve matching dishes, and relax the budget, then the town, when nothing fits.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<int>  $exclude
     * @return array{0: Collection<int, Recommendation>, 1: string|null}
     */
    private function findRecommendations(PreferenceProfile $profile, array $filters, array $exclude = []): array
    {
        $run = function (PreferenceProfile $profile, array $filters) use ($exclude) {
            $results = $this->engine->recommend($profile, self::CANDIDATES, $this->engineFilters($filters))
                ->reject(fn (Recommendation $r) => in_array($r->restaurant->id, $exclude, true));
            $results = $this->withMatchingDishes($results, $filters);
            if ($filters['open_now'] ?? false) {
                $results = $results->filter(fn (Recommendation $r) => $r->restaurant->isOpenNow() === true);
            }

            return $results->take(self::RECOMMENDATIONS)->values();
        };

        $results = $run($profile, $filters);
        $relaxed = null;
        if ($results->isEmpty() && isset($filters['max_price']) && $exclude === []) {
            $loose = array_diff_key($filters, array_flip(['max_price', 'min_price', 'budget_label', 'assumed_budget']));
            $results = $run($profile->with(['maxPrice' => null, 'budgetLabel' => null]), $loose);
            $relaxed = $results->isNotEmpty() ? 'budget' : null;
        }
        if ($results->isEmpty() && isset($filters['municipality']) && $exclude === []) {
            $results = $run($profile->with(['municipality' => null]), array_diff_key($filters, ['municipality' => true]));
            $relaxed = $results->isNotEmpty() ? 'municipality' : null;
        }

        return [$results, $relaxed];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function engineFilters(array $filters): array
    {
        $keywords = $filters['keywords'] ?? [];
        $restaurantIds = null;
        if ($keywords !== []) {
            // Live lookup, so newly added dishes are found.
            $restaurantIds = MenuItem::query()->available()
                ->where(fn (Builder $dish) => collect($keywords)->each(fn (string $word) => $dish
                    ->orWhere('name', 'like', '%'.addcslashes($word, '%_\\').'%')
                    ->orWhere('description', 'like', '%'.addcslashes($word, '%_\\').'%')))
                ->distinct()->pluck('restaurant_id')->all();
        }
        $cuisine = collect($filters['cuisines'] ?? [])->reject(fn ($c) => $c === 'filipino')->first();

        return array_filter([
            'municipality' => $filters['municipality'] ?? null,
            'category_ids' => $filters['category_ids'] ?? [],
            'restaurant_ids' => $restaurantIds,
            'search' => $cuisine,
        ], fn ($value) => $value !== null && $value !== []) + ($restaurantIds === [] ? ['restaurant_ids' => [0]] : []);
    }

    /**
     * Replace each recommendation's dishes with the ones that match what was asked
     * (food, budget, dietary need); drop restaurants with none when food was asked for.
     *
     * @param  Collection<int, Recommendation>  $results
     * @param  array<string, mixed>  $filters
     * @return Collection<int, Recommendation>
     */
    private function withMatchingDishes(Collection $results, array $filters): Collection
    {
        $foodFilter = ($filters['category_ids'] ?? []) !== [] || ($filters['keywords'] ?? []) !== [] || ($filters['food_attributes'] ?? []) !== [];
        $max = $filters['max_price'] ?? null;
        $min = $filters['min_price'] ?? null;

        return $results->map(function (Recommendation $r) use ($filters, $foodFilter, $max, $min) {
            $dishes = $r->restaurant->menuItems
                ->filter(fn (MenuItem $dish) => $max === null || (float) $dish->price <= $max)
                ->filter(fn (MenuItem $dish) => $min === null || (float) $dish->price >= $min)
                ->filter(fn (MenuItem $dish) => $this->dishMatches($dish, $filters))
                ->sortBy(fn (MenuItem $dish) => (float) $dish->price)
                ->values();

            if ($foodFilter && $dishes->isEmpty()) {
                return null;
            }

            return new Recommendation(
                restaurant: $r->restaurant,
                match: $r->match,
                rankScore: $r->rankScore,
                reasons: [...$this->chatReasons($dishes->first(), $filters), ...$r->reasons],
                dishes: ($foodFilter || $max !== null ? $dishes : $r->dishes)->take(RecommendationEngine::DISHES_PER_RESTAURANT)->values(),
                distanceKm: $r->distanceKm,
            );
        })->filter()->values();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function dishMatches(MenuItem $dish, array $filters): bool
    {
        $categories = $filters['category_ids'] ?? [];
        $keywords = $filters['keywords'] ?? [];
        if ($categories !== [] || $keywords !== []) {
            $text = mb_strtolower($dish->name.' '.$dish->description);
            $synonyms = $this->categorySynonyms($categories);
            $food = in_array($dish->food_category_id, $categories, true)
                // An uncategorised dish at a restaurant tagged with the category counts.
                || ($dish->food_category_id === null && $dish->restaurant_id !== null
                    && array_intersect($categories, $this->restaurantCategoryIds($dish->restaurant_id)) !== [])
                || collect([...$keywords, ...$synonyms])->contains(fn (string $word) => (bool) preg_match('/\b'.preg_quote(mb_strtolower($word), '/').'\b/u', $text));
            if (! $food) {
                return false;
            }
        }

        foreach ($filters['food_attributes'] ?? [] as $attribute) {
            $tagged = in_array($attribute, $dish->food_attributes ?? [], true);
            $ok = match ($attribute) {
                // Untagged dishes count as pork-free when nothing about them says pork.
                'no_pork' => $tagged || ($dish->category?->slug !== 'pork' && ! preg_match(self::PORK_WORDS, $dish->name.' '.$dish->description)),
                'vegetarian' => $tagged || ($dish->category?->slug === 'vegetables' && ! preg_match(self::MEAT_WORDS, $dish->name.' '.$dish->description)),
                'spicy' => $tagged || (bool) preg_match('/\b(spicy|maanghang|bicol express|sili|chili)\b/iu', $dish->name.' '.$dish->description),
                default => $tagged,
            };
            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    /** @var array<string, list<string>> */
    private array $synonymCache = [];

    /** @var array<int, list<int>> */
    private array $restaurantCategoryCache = [];

    /**
     * Words that name the requested categories ("bangus" for Seafood), from the
     * category records (so administrator-added categories work too) and the
     * interpreter's synonym list.
     *
     * @param  list<int>  $categoryIds
     * @return list<string>
     */
    private function categorySynonyms(array $categoryIds): array
    {
        $key = implode(',', $categoryIds);
        if ($categoryIds === []) {
            return [];
        }

        return $this->synonymCache[$key] ??= FoodCategory::query()->whereKey($categoryIds)->get(['name', 'slug'])
            ->flatMap(fn (FoodCategory $category) => [mb_strtolower($category->name), ...(MessageInterpreter::CATEGORY_SYNONYMS[$category->slug] ?? [])])
            ->reject(fn (string $word) => in_array($word, ['food', 'ulam', 'local food'], true))
            ->unique()->values()->all();
    }

    /**
     * @return list<int>
     */
    private function restaurantCategoryIds(int $restaurantId): array
    {
        return $this->restaurantCategoryCache[$restaurantId] ??= Restaurant::query()->find($restaurantId)?->categories()->pluck('food_categories.id')->all() ?? [];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array{factor: string, text: string}>
     */
    private function chatReasons(?MenuItem $dish, array $filters): array
    {
        if ($dish === null) {
            return [];
        }
        $parts = ["Serves {$dish->name} (".ReplyWriter::price($dish->price).')'];
        if (isset($filters['max_price'])) {
            $parts[] = 'within your '.str_replace('up to ', '', $filters['budget_label'] ?? ReplyWriter::price($filters['max_price'])).' budget';
        }

        return [['factor' => 'chat_match', 'text' => implode(', ', $parts)]];
    }

    /**
     * @param  Collection<int, Recommendation>  $results
     * @param  array<string, mixed>  $filters
     */
    private function recommendationText(Collection $results, array $filters, ?string $relaxed, bool $usesSaved, bool $refining, PreferenceProfile $saved, ChatQuery $query, ReplyWriter $writer): string
    {
        $criteria = $writer->criteria($filters);
        $notFound = $query->unmatchedWords !== [] && count($query->unmatchedWords) <= 3 && $query->keywords === [] && ! $query->hasFoodCriteria()
            ? 'I couldn\'t find dishes called “'.implode('”, “', $query->unmatchedWords).'” on DineAI. '
            : '';

        if ($results->isEmpty()) {
            return $notFound.$writer->say('no_results', ['criteria' => $criteria]);
        }

        $intro = match (true) {
            $relaxed === 'budget' => $writer->say('relaxed_budget', ['budget' => $filters['budget_label'], 'criteria' => $writer->criteria($filters, withBudget: false)]),
            $relaxed === 'municipality' => $writer->say('relaxed_municipality', ['town' => ucfirst($filters['municipality']), 'criteria' => $writer->criteria($filters, withTown: false)]),
            $usesSaved => $writer->say('search_saved', ['saved' => $this->savedSummary($saved)]),
            $refining => $writer->say('search_refined', ['criteria' => $criteria, 'change' => '']),
            default => $writer->say('search_new', ['criteria' => $criteria]),
        };
        $cheap = ($filters['assumed_budget'] ?? false) && $relaxed !== 'budget'
            ? $writer->say('cheap_note', ['limit' => number_format(MessageInterpreter::CHEAP_LIMIT)]) : '';

        $lines = $results->values()->map(function (Recommendation $r, int $i) use ($writer) {
            $restaurant = $r->restaurant;
            $dish = $r->dishes->first();
            $rating = (int) $restaurant->reviews_count > 0 ? ' · ★ '.round((float) $restaurant->rating_average, 1).' ('.$restaurant->reviews_count.')' : '';
            $dishText = $dish ? ' — '.($writer->lang() === 'en' ? 'try the ' : '').$dish->name.' ('.ReplyWriter::price($dish->price).')' : '';

            return ($i + 1).". {$restaurant->name}, {$restaurant->municipality->label()}{$dishText}{$rating}";
        })->implode("\n");

        $diet = ($filters['unsupported_dietary'] ?? []) !== []
            ? $writer->say('unsupported_diet', ['diet' => ReplyWriter::join(array_map(fn ($d) => ReplyWriter::attributeLabel($d, $writer->lang()), $filters['unsupported_dietary']), $writer->lang())]) : '';
        $closing = match ($writer->lang()) {
            'tl' => "\nGusto mo bang makita ang menu, address, o iba pang options?",
            'tg' => "\nGusto mo bang i-check ang menu, address, o more options?",
            default => "\nWant the menu, directions, or more options?",
        };

        // "…in Gloria (I took “affordable” to mean ₱150 or less per dish.):" reads better
        // with the note before the list's colon than after it.
        if ($cheap !== '' && str_ends_with($intro, ':')) {
            $intro = substr($intro, 0, -1).$cheap.':';
            $cheap = '';
        }

        return $notFound.$intro.$cheap."\n".$lines.$diet.$closing;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function onlySavedPreferences(array $filters): bool
    {
        return array_diff_key($filters, array_flip(['meal_time', 'unsupported_dietary'])) === [];
    }

    /**
     * Conversation filters layered over the saved preferences; the saved values are
     * never changed.
     *
     * @param  array<string, mixed>  $filters
     */
    private function profileFor(array $filters, PreferenceProfile $saved): PreferenceProfile
    {
        $overrides = [];
        if (($filters['category_ids'] ?? []) !== []) {
            $overrides['categoryIds'] = $filters['category_ids'];
        }
        if (isset($filters['max_price'])) {
            $overrides['maxPrice'] = (float) $filters['max_price'];
            $overrides['budgetLabel'] = $filters['budget_label'] ?? null;
        }
        if (isset($filters['municipality'])) {
            $overrides['municipality'] = Municipality::from($filters['municipality']);
            $overrides['origin'] = null;
        }
        if (($filters['food_attributes'] ?? []) !== []) {
            $overrides['foodAttributes'] = $filters['food_attributes'];
        }

        return $saved->with($overrides);
    }

    // ------------------------------------------------------------------ questions about results

    /**
     * @return array<string, mixed>
     */
    private function compare(ChatQuery $query, string $message, ConversationContext $context, ReplyWriter $writer): array
    {
        if ($query->restaurants->count() >= 2) {
            $context->focusId = $query->restaurants->first()->id;

            return $this->answers->compareRestaurants($query->restaurants, $writer);
        }
        if (count($query->mentionedDishes) >= 2) {
            return $this->answers->foodInformation($query, $message, $writer);
        }
        $previous = $this->previousRestaurants($context);
        if ($previous->count() >= 2) {
            $answer = $this->answers->comparePrevious($previous, $context->filters, $message, $writer);
            // The winner becomes "that restaurant" for the next question.
            $context->focusId = $answer['restaurant']['id'] ?? $context->focusId;

            return $answer;
        }
        if ($previous->count() === 1) {
            return ['reply' => match ($writer->lang()) {
                'tl' => "Isa lang ang ipinakita ko ({$previous->first()->name}). Magpa-rekomenda pa ng iba para may maikumpara tayo.",
                'tg' => "Isa lang ang na-show ko ({$previous->first()->name}). Ask for more options para may ma-compare tayo.",
                default => "I only showed one restaurant ({$previous->first()->name}). Ask for more options and I can compare them.",
            }];
        }

        return ['reply' => match ($writer->lang()) {
            'tl' => 'Sabihin mo ang pangalan ng dalawang kainan na ikukumpara, o magpa-rekomenda ka muna.',
            'tg' => 'Sabihin mo ang names ng dalawang resto na i-compare, or ask for recommendations first.',
            default => 'Tell me two restaurants to compare, or ask me for recommendations first and then ask which one is cheaper or better rated.',
        }];
    }

    /**
     * @return array<string, mixed>
     */
    private function rating(ChatQuery $query, ConversationContext $context, ReplyWriter $writer): array
    {
        if ($query->restaurants->isNotEmpty()) {
            $context->focusId = $query->restaurants->first()->id;

            return $this->answers->ratingOf($query->restaurants->first(), $writer);
        }
        $previous = $this->previousRestaurants($context);
        if ($previous->isNotEmpty()) {
            $result = $this->answers->rankByRating($previous, $writer);
            $context->focusId = $result['restaurant']['id'] ?? $context->focusId;

            return $result;
        }

        return $this->answers->topRated($query->municipality ?? $context->municipality(), $writer);
    }

    /**
     * @return array<string, mixed>
     */
    private function aboutTarget(ChatQuery $query, ConversationContext $context, ReplyWriter $writer, string $kind, string $message): array
    {
        $restaurant = $this->target($query, $context);
        if ($restaurant === null) {
            return ['reply' => $writer->say('need_restaurant')];
        }
        $context->focusId = $restaurant->id;

        return match ($kind) {
            'location' => $this->answers->location($restaurant, $writer),
            'menu' => $this->answers->menu($restaurant, $query->maxPrice ?? null, $query->budgetLabel, $writer, $query->categoryIds),
            default => $this->answers->information($restaurant, $message, $writer),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function price(ChatQuery $query, ConversationContext $context, ReplyWriter $writer): array
    {
        if ($query->dishes->isNotEmpty()) {
            $scope = $query->restaurants->isNotEmpty() ? $query->restaurants->pluck('id')->all()
                : ($query->referencesPrevious ? $context->resultIds : []);

            return $this->answers->dishPrices($query, $scope, $writer);
        }
        // "Magkano ang sisig sa Bansud?" names a dish but no restaurant: price that dish, not
        // the restaurant the conversation last showed.
        if ($query->mentionedDishes !== [] && $query->restaurants->isEmpty()) {
            return $this->answers->dishPrices($query, $query->referencesPrevious ? $context->resultIds : [], $writer);
        }
        $restaurant = $this->target($query, $context);
        if ($restaurant === null) {
            return ['reply' => $writer->say('need_restaurant')];
        }
        $context->focusId = $restaurant->id;

        return $this->answers->priceRange($restaurant, $writer);
    }

    /**
     * @return array<string, mixed>
     */
    private function followUp(User $customer, ChatQuery $query, string $message, ConversationContext $context, PreferenceProfile $saved, ReplyWriter $writer): array
    {
        $previous = $this->previousRestaurants($context);
        $ordinal = $this->ordinal($message);
        if ($ordinal !== null && $previous->isNotEmpty()) {
            $restaurant = $ordinal === -1 ? $previous->last() : $previous->get($ordinal);
            if ($restaurant !== null) {
                $context->focusId = $restaurant->id;

                return $this->answers->information($restaurant, '', $writer);
            }
        }

        if ($query->restaurants->isNotEmpty()) {
            $context->focusId = $query->restaurants->first()->id;

            return $this->answers->information($query->restaurants->first(), '', $writer);
        }

        if (! $context->activeSearch) {
            return $this->search($customer, $query->withIntent(ChatQuery::INTENT_RESTAURANT_SEARCH), $context, $saved, $writer);
        }

        // "Any others?" / "Ano pa?": the next results for the same search.
        $profile = $this->onlySavedPreferences($context->filters) ? $saved : $this->profileFor($context->filters, $saved);
        [$results] = $this->findRecommendations($profile, $context->filters, $context->shownIds);
        if ($results->isEmpty()) {
            return ['reply' => $writer->say('more_none', ['criteria' => $writer->criteria($context->filters)])];
        }
        $this->recorder->record($customer, RecommendationLog::CONTEXT_CHATBOT, $profile, $results);
        $context->remember($results->map(fn (Recommendation $r) => $r->restaurant->id)->all());

        $lines = $results->values()->map(fn (Recommendation $r, int $i) => ($i + 1).". {$r->restaurant->name}, {$r->restaurant->municipality->label()}"
            .($r->dishes->first() ? " — {$r->dishes->first()->name} (".ReplyWriter::price($r->dishes->first()->price).')' : ''))->implode("\n");

        return [
            'reply' => $writer->say('more_intro', ['criteria' => $writer->criteria($context->filters)])."\n".$lines,
            'recommendations' => RecommendationResource::collection($results)->resolve(),
        ];
    }

    /**
     * The restaurant a question is about: named in the message, else the one the
     * conversation is focused on, else the top result shown last.
     */
    private function target(ChatQuery $query, ConversationContext $context): ?Restaurant
    {
        if ($query->restaurants->isNotEmpty()) {
            return $query->restaurants->first();
        }
        $id = $context->focusId ?? ($context->resultIds[0] ?? null);

        return $id === null ? null : Restaurant::query()->listed()->inSecondDistrict()->find($id);
    }

    /**
     * Restaurants shown last, re-read from the database (anything since hidden is dropped).
     *
     * @return Collection<int, Restaurant>
     */
    private function previousRestaurants(ConversationContext $context): Collection
    {
        if ($context->resultIds === []) {
            return collect();
        }
        $found = Restaurant::query()->listed()->inSecondDistrict()->whereKey($context->resultIds)
            ->with(['menuItems' => fn ($items) => $items->available()->with('category')->orderBy('price')])
            ->get()->keyBy('id');

        return collect($context->resultIds)->map(fn (int $id) => $found->get($id))->filter()->values();
    }

    private function ordinal(string $message): ?int
    {
        $text = mb_strtolower($message);

        return match (true) {
            (bool) preg_match('/\b(first|1st|una|unang|top one)\b/u', $text) => 0,
            (bool) preg_match('/\b(second|2nd|pangalawa|ikalawa)\b/u', $text) => 1,
            (bool) preg_match('/\b(third|3rd|pangatlo|ikatlo)\b/u', $text) => 2,
            (bool) preg_match('/\b(last|huli|huling)\b/u', $text) => -1,
            default => null,
        };
    }

    // ------------------------------------------------------------------ payload helpers

    private function savedSummary(PreferenceProfile $profile): string
    {
        return collect([
            $profile->categoryNames === [] ? null : RecommendationExplainer::list(array_values($profile->categoryNames)),
            $profile->budgetLabel,
            $profile->municipality?->label() ?? 'anywhere in the district',
        ])->filter()->implode(' · ');
    }

    /**
     * @return array<string, mixed>
     */
    private function understood(ChatQuery $query): array
    {
        return [
            'intent' => $query->intent,
            'budget_label' => $query->budgetLabel,
            'municipality_label' => $query->municipality?->label(),
            'categories' => array_values($query->categoryNames),
            'cuisines' => $query->cuisines,
            'food_attributes' => array_map(fn (string $value) => ['value' => $value, 'label' => ReplyWriter::attributeLabel($value)], $query->foodAttributes),
            'unsupported_dietary' => $query->unsupportedDietary,
            'keywords' => $query->keywords,
            'outside_area' => $query->outsideArea,
            'restaurants' => $query->restaurants->map(fn (Restaurant $restaurant) => ['id' => $restaurant->id, 'name' => $restaurant->name])->values()->all(),
        ];
    }

    /**
     * @return list<string>
     */
    private function townSuggestions(ReplyWriter $writer): array
    {
        return array_map(fn (Municipality $town) => $writer->lang() === 'en' ? "In {$town->label()}" : "Sa {$town->label()}", Municipality::secondDistrict());
    }

    /**
     * @return list<string>
     */
    private function followUps(ConversationContext $context, ReplyWriter $writer): array
    {
        if ($context->resultIds !== []) {
            return match ($writer->lang()) {
                'tl' => ['Alin ang mas mura?', 'Alin ang may pinakamataas na rating?', 'Saan banda iyon?', 'Ano pa?'],
                'tg' => ['Alin ang mas cheap?', 'Alin ang highest rating?', 'Saan located yun?', 'More options please'],
                default => ['Which one is cheaper?', 'Which has the highest rating?', 'Where is that restaurant?', 'Any others?'],
            };
        }

        return match ($writer->lang()) {
            'tl' => ['Manok na hanggang ₱150 sa Gloria', 'Saan may masarap na kainan sa Pinamalayan?', 'Ano ang kinilaw?'],
            'tg' => ['Chicken meals below ₱150 sa Gloria', 'Saan may masarap na resto sa Roxas?', 'Ano ang kinilaw?'],
            default => ['Chicken meals under ₱150 in Gloria', 'Seafood in Roxas', 'What is kinilaw?'],
        };
    }
}
