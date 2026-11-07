<?php

namespace App\Services\Chatbot;

use App\Enums\FoodAttribute;
use App\Http\Resources\RecommendationResource;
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
use App\Support\OpeningHours;
use Illuminate\Support\Collection;

/**
 * The DineAI food assistant. Every answer is built from database records through the
 * same RecommendationEngine as the Discover feed, so restaurants, dishes, prices and
 * hours are never invented. When something isn't stored, the reply says so.
 *
 * The raw message is not stored; only the understood criteria are logged with the
 * recommendations shown (RecommendationRecorder).
 */
class ChatbotService
{
    private const RECOMMENDATIONS = 3;

    private const MENU_LINES = 8;

    private const PRICE_LINES = 6;

    public function __construct(
        private MessageInterpreter $interpreter,
        private PreferenceRetriever $preferences,
        private RecommendationEngine $engine,
        private RecommendationRecorder $recorder,
    ) {}

    /**
     * @return array{reply: string, recommendations: list<mixed>, dishes: list<array<string, mixed>>, comparison: list<array<string, mixed>>, restaurant: array{id: int, name: string}|null, understood: array<string, mixed>, suggestions: list<string>}
     */
    public function reply(User $customer, string $message): array
    {
        $query = $this->interpreter->interpret($message);
        $profile = $this->preferences->forCustomer($customer);

        $answer = match ($query->intent) {
            ChatQuery::INTENT_GREETING => $this->text("Hi {$this->firstName($customer)}! Tell me what you're craving, your budget, or a municipality in the 2nd District, and I'll find restaurants from DineAI's listings."),
            ChatQuery::INTENT_THANKS => $this->text("You're welcome! Ask me anytime you're hungry."),
            ChatQuery::INTENT_HELP => $this->text($this->helpText()),
            ChatQuery::INTENT_HOURS => $this->hours($query),
            ChatQuery::INTENT_CONTACT => $this->contact($query),
            ChatQuery::INTENT_MENU => $this->menu($query),
            ChatQuery::INTENT_COMPARE => $this->compare($query),
            ChatQuery::INTENT_PRICE => $query->dishes->isNotEmpty() ? $this->prices($query) : $this->recommend($customer, $query, $profile),
            default => $this->recommend($customer, $query, $profile),
        };

        return [
            'reply' => $answer['reply'],
            'recommendations' => $answer['recommendations'] ?? [],
            'dishes' => $answer['dishes'] ?? [],
            'comparison' => $answer['comparison'] ?? [],
            'restaurant' => $answer['restaurant'] ?? null,
            'understood' => $this->understood($query),
            'suggestions' => $answer['suggestions'] ?? $this->followUps($query),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function recommend(User $customer, ChatQuery $query, PreferenceProfile $saved): array
    {
        if ($query->outsideArea !== null && $query->municipality === null) {
            return $this->text("DineAI only covers the 2nd District of Oriental Mindoro (Bansud, Bongabong, Bulalacao, Gloria, Mansalay, Pinamalayan and Roxas), so I don't have restaurants in {$query->outsideArea}. Try one of those municipalities instead.");
        }

        $usesSavedPreferences = ! $query->hasCriteria();
        $profile = $usesSavedPreferences ? $saved : $this->profileFor($query, $saved);
        $filters = array_filter([
            'municipality' => $query->municipality?->value,
            'category_ids' => $query->categoryIds,
            'restaurant_ids' => $query->keywords !== [] ? $query->dishes->pluck('restaurant_id')->unique()->values()->all() : null,
        ]);

        $results = $this->openNowOnly($query, $this->engine->recommend($profile, $query->openNow ? 20 : self::RECOMMENDATIONS, $filters));
        $relaxed = null;

        // Nothing matched every condition: try again without the budget, then without the place.
        if ($results->isEmpty() && $query->maxPrice !== null) {
            $results = $this->openNowOnly($query, $this->engine->recommend($profile->with(['maxPrice' => null, 'budgetLabel' => null]), self::RECOMMENDATIONS, $filters));
            $relaxed = $results->isNotEmpty() ? 'budget' : null;
        }
        if ($results->isEmpty() && $query->municipality !== null) {
            $results = $this->openNowOnly($query, $this->engine->recommend($profile, self::RECOMMENDATIONS, array_diff_key($filters, ['municipality' => true])));
            $relaxed = $results->isNotEmpty() ? 'municipality' : null;
        }

        $results = $results->take(self::RECOMMENDATIONS)->values();

        if ($results->isNotEmpty()) {
            $this->recorder->record($customer, RecommendationLog::CONTEXT_CHATBOT, $profile, $results);
        }

        return [
            'reply' => $this->recommendationText($query, $saved, $usesSavedPreferences, $results, $relaxed),
            'recommendations' => RecommendationResource::collection($results)->resolve(),
        ];
    }

    /**
     * @param  Collection<int, Recommendation>  $results
     */
    private function recommendationText(ChatQuery $query, PreferenceProfile $saved, bool $usesSavedPreferences, Collection $results, ?string $relaxed): string
    {
        $criteria = $this->criteriaText($query);
        $notFound = $query->unmatchedWords !== [] && count($query->unmatchedWords) <= 3 && $query->keywords === []
            ? 'I couldn\'t find dishes called “'.implode('”, “', $query->unmatchedWords).'” on DineAI. '
            : '';

        if ($results->isEmpty()) {
            return $notFound.($criteria === ''
                ? "I couldn't find a listed restaurant with available dishes that fits your saved preferences yet. Try a different category or budget."
                : "I couldn't find a listed restaurant with {$criteria}. Try a higher budget, another municipality or a different food category.");
        }

        $count = $results->count();
        $noun = $count === 1 ? 'restaurant' : 'restaurants';

        $intro = match (true) {
            $relaxed === 'budget' => "Nothing fits {$query->budgetLabel} right now, so here ".($count === 1 ? 'is' : 'are')." {$count} {$noun} ".$this->criteriaText($query, withBudget: false).' if you can spend a bit more:',
            $relaxed === 'municipality' => "I couldn't find a match in {$query->municipality->label()}, so here ".($count === 1 ? 'is' : 'are')." the closest {$noun} ".$this->criteriaText($query, withMunicipality: false).' elsewhere in the district:',
            $usesSavedPreferences => "Based on your saved preferences ({$this->savedSummary($saved)}), here ".($count === 1 ? 'is' : 'are')." {$count} {$noun} for you:",
            default => 'Here '.($count === 1 ? 'is' : 'are')." {$count} {$noun} {$criteria}:",
        };

        $cheap = $query->assumedBudget && $relaxed !== 'budget'
            ? ' (I took “budget-friendly” to mean ₱'.number_format(MessageInterpreter::CHEAP_LIMIT).' or less per dish.)'
            : '';

        $lines = $results->map(function (Recommendation $recommendation) {
            $restaurant = $recommendation->restaurant;
            $dish = $recommendation->dishes->first();
            $dishText = $dish ? " — try the {$dish->name} (₱".self::price($dish->price).')' : '';

            return "• {$restaurant->name}, {$restaurant->municipality->label()}{$dishText}";
        })->implode("\n");

        return $notFound.$intro.$cheap."\n".$lines;
    }

    /**
     * Ask-time criteria layered over the saved preferences. Anything the message names
     * replaces the saved value for this reply only.
     */
    private function profileFor(ChatQuery $query, PreferenceProfile $saved): PreferenceProfile
    {
        $overrides = [];

        if ($query->categoryIds !== []) {
            $overrides['categoryIds'] = $query->categoryIds;
        }
        if ($query->maxPrice !== null) {
            $overrides['maxPrice'] = $query->maxPrice;
            $overrides['budgetLabel'] = $query->budgetLabel;
        }
        if ($query->municipality !== null) {
            $overrides['municipality'] = $query->municipality;
            $overrides['origin'] = null;
        }
        if ($query->foodAttributes !== []) {
            $overrides['foodAttributes'] = $query->foodAttributes;
        }

        return $saved->with($overrides);
    }

    /**
     * @param  Collection<int, Recommendation>  $results
     * @return Collection<int, Recommendation>
     */
    private function openNowOnly(ChatQuery $query, Collection $results): Collection
    {
        return $query->openNow
            ? $results->filter(fn (Recommendation $recommendation) => $recommendation->restaurant->isOpenNow() === true)->values()
            : $results;
    }

    /**
     * @return array<string, mixed>
     */
    private function hours(ChatQuery $query): array
    {
        $restaurant = $query->restaurants->first();

        if (empty($restaurant->opening_hours)) {
            $contact = $restaurant->contact_number ? " You can call them at {$restaurant->contact_number} to confirm." : '';

            return $this->about($restaurant, "{$restaurant->name} hasn't added its opening hours to DineAI yet.{$contact}");
        }

        $today = strtolower(now(OpeningHours::TIMEZONE)->format('D'));
        $schedule = collect(OpeningHours::schedule($restaurant->opening_hours));
        $todayEntry = $schedule->firstWhere('day', $today);
        $open = $restaurant->isOpenNow();
        $status = $open === null ? '' : ($open ? ' It is open right now.' : ' It is closed right now.');
        $week = $schedule->map(fn (array $day) => "• {$day['label']}: {$day['text']}")->implode("\n");

        return $this->about($restaurant, "{$restaurant->name} — today ({$todayEntry['label']}): {$todayEntry['text']}.{$status}\n{$week}");
    }

    /**
     * @return array<string, mixed>
     */
    private function contact(ChatQuery $query): array
    {
        $restaurant = $query->restaurants->first();
        $details = collect([
            $restaurant->address ? "Address: {$restaurant->address}, {$restaurant->municipality->label()}" : "Municipality: {$restaurant->municipality->label()}",
            $restaurant->contact_number ? "Phone: {$restaurant->contact_number}" : null,
            $restaurant->email ? "Email: {$restaurant->email}" : null,
        ])->filter()->map(fn (string $line) => "• {$line}")->implode("\n");

        $missing = $restaurant->contact_number === null && $restaurant->email === null ? "\nThey haven't listed a phone number or email on DineAI." : '';

        return $this->about($restaurant, "Here's how to reach {$restaurant->name}:\n{$details}{$missing}");
    }

    /**
     * @return array<string, mixed>
     */
    private function menu(ChatQuery $query): array
    {
        $restaurant = $query->restaurants->first();
        $dishes = $restaurant->menuItems()->available()
            ->when($query->maxPrice !== null, fn ($items) => $items->where('price', '<=', $query->maxPrice))
            ->orderBy('price')
            ->get();

        if ($dishes->isEmpty()) {
            $reason = $query->maxPrice !== null
                ? "{$restaurant->name} has no available dishes {$query->budgetLabel}."
                : "{$restaurant->name} hasn't listed any available dishes on DineAI yet.";

            return $this->about($restaurant, $reason);
        }

        $lines = $dishes->take(self::MENU_LINES)->map(fn (MenuItem $dish) => "• {$dish->name} — ₱".self::price($dish->price))->implode("\n");
        $more = $dishes->count() > self::MENU_LINES ? "\n…and ".($dishes->count() - self::MENU_LINES).' more on the restaurant page.' : '';
        $filter = $query->maxPrice !== null ? " {$query->budgetLabel}" : '';

        return $this->about($restaurant, "Available dishes at {$restaurant->name}{$filter}:\n{$lines}{$more}");
    }

    /**
     * @return array<string, mixed>
     */
    private function prices(ChatQuery $query): array
    {
        $dishes = $query->dishes
            ->when($query->municipality, fn (Collection $items) => $items->filter(fn (MenuItem $dish) => $dish->restaurant->municipality === $query->municipality))
            ->when($query->maxPrice !== null, fn (Collection $items) => $items->filter(fn (MenuItem $dish) => (float) $dish->price <= $query->maxPrice))
            ->sortBy(fn (MenuItem $dish) => (float) $dish->price)
            ->values();

        if ($dishes->isEmpty()) {
            return $this->text('I found “'.implode('”, “', $query->keywords).'” on DineAI, but not with those conditions. Try another municipality or a higher budget.');
        }

        $lines = $dishes->take(self::PRICE_LINES)
            ->map(fn (MenuItem $dish) => "• {$dish->name} — ₱".self::price($dish->price)." at {$dish->restaurant->name} ({$dish->restaurant->municipality->label()})")
            ->implode("\n");

        return [
            'reply' => 'Prices listed on DineAI for “'.implode('”, “', $query->keywords)."”:\n{$lines}",
            'dishes' => $dishes->take(self::PRICE_LINES)->map(fn (MenuItem $dish) => [
                'id' => $dish->id,
                'name' => $dish->name,
                'price' => (float) $dish->price,
                'restaurant' => ['id' => $dish->restaurant->id, 'name' => $dish->restaurant->name, 'municipality_label' => $dish->restaurant->municipality->label()],
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function compare(ChatQuery $query): array
    {
        if ($query->restaurants->count() < 2) {
            return $this->text('Tell me the names of two restaurants to compare, for example: “Compare Kusina ni Juan and Roxas Grill”.');
        }

        $rows = $query->restaurants->take(3)->map(function (Restaurant $restaurant) {
            $prices = $restaurant->menuItems()->available()->pluck('price')->map(fn ($price) => (float) $price);
            $rating = $restaurant->ratingSummary();

            return [
                'id' => $restaurant->id,
                'name' => $restaurant->name,
                'municipality_label' => $restaurant->municipality->label(),
                'cuisine' => $restaurant->cuisine,
                'rating' => $rating['average'],
                'reviews_count' => $rating['count'],
                'price_range' => $prices->isEmpty() ? null : ['min' => $prices->min(), 'max' => $prices->max()],
                'dishes_count' => $prices->count(),
                'is_open_now' => $restaurant->isOpenNow(),
            ];
        })->values();

        $lines = $rows->map(function (array $row) {
            $rating = $row['rating'] === null ? 'not rated yet' : "{$row['rating']}★ ({$row['reviews_count']} ".($row['reviews_count'] === 1 ? 'review' : 'reviews').')';
            $prices = $row['price_range'] === null ? 'no dishes listed' : '₱'.self::price($row['price_range']['min']).'–₱'.self::price($row['price_range']['max']);
            $open = match ($row['is_open_now']) {
                true => 'open now',
                false => 'closed now',
                null => 'hours not provided',
            };

            return "• {$row['name']} ({$row['municipality_label']}): {$rating}; dishes {$prices}; {$open}";
        })->implode("\n");

        return [
            'reply' => "Here's how they compare, from DineAI's records:\n{$lines}",
            'comparison' => $rows->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function about(Restaurant $restaurant, string $reply): array
    {
        return [
            'reply' => $reply,
            'restaurant' => ['id' => $restaurant->id, 'name' => $restaurant->name],
            'suggestions' => ["What's on the menu at {$restaurant->name}?", "Is {$restaurant->name} open now?", "How can I contact {$restaurant->name}?"],
        ];
    }

    /**
     * @return array{reply: string}
     */
    private function text(string $reply): array
    {
        return ['reply' => $reply];
    }

    private function criteriaText(ChatQuery $query, bool $withBudget = true, bool $withMunicipality = true): string
    {
        $parts = [];

        if ($query->categoryNames !== []) {
            $parts[] = 'serving '.RecommendationExplainer::list(array_values($query->categoryNames));
        }
        if ($query->keywords !== []) {
            $parts[] = 'with “'.implode('”, “', $query->keywords).'”';
        }
        if ($query->foodAttributes !== []) {
            $parts[] = 'with '.RecommendationExplainer::list(array_map(fn (array $attribute) => strtolower($attribute['label']), FoodAttribute::describe($query->foodAttributes))).' dishes';
        }
        if ($withBudget && $query->budgetLabel !== null) {
            $parts[] = "with dishes {$query->budgetLabel}";
        }
        if ($withMunicipality && $query->municipality !== null) {
            $parts[] = "in {$query->municipality->label()}";
        } elseif ($withMunicipality && $query->nearMe) {
            $parts[] = 'near your preferred municipality';
        }
        if ($query->openNow) {
            $parts[] = 'open right now';
        }

        return implode(' ', $parts);
    }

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
            'food_attributes' => FoodAttribute::describe($query->foodAttributes),
            'keywords' => $query->keywords,
            'restaurants' => $query->restaurants->map(fn (Restaurant $restaurant) => ['id' => $restaurant->id, 'name' => $restaurant->name])->values()->all(),
        ];
    }

    /**
     * @return list<string>
     */
    private function followUps(ChatQuery $query): array
    {
        $place = $query->municipality?->label() ?? 'Pinamalayan';

        return [
            "Something cheaper in {$place}",
            'Seafood under ₱200',
            'What can I eat that is open now?',
        ];
    }

    private function helpText(): string
    {
        return "I find restaurants and dishes from DineAI's listings in the 2nd District of Oriental Mindoro. Try:\n"
            ."• “Seafood under ₱200 in Roxas”\n"
            ."• “Something spicy near me”\n"
            ."• “What's on the menu at <restaurant>?”\n"
            ."• “Is <restaurant> open now?”\n"
            ."• “Compare <restaurant> and <restaurant>”\n"
            .'If you don\'t mention a budget, place or food, I use your saved preferences.';
    }

    private function firstName(User $customer): string
    {
        return explode(' ', trim($customer->name))[0];
    }

    private static function price(float|string $price): string
    {
        $value = (float) $price;

        return floor($value) == $value ? number_format($value) : number_format($value, 2);
    }
}
