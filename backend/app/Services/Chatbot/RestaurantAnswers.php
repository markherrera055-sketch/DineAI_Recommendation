<?php

namespace App\Services\Chatbot;

use App\Enums\Municipality;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Support\OpeningHours;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Answers about specific restaurants, dishes and food. Every fact is read from the
 * restaurant and menu records when the question is asked; anything a restaurant
 * hasn't stored is reported as missing, never filled in.
 */
class RestaurantAnswers
{
    private const MENU_LINES = 8;

    private const PRICE_LINES = 6;

    // ------------------------------------------------------------------ single restaurant

    /**
     * @return array<string, mixed>
     */
    public function location(Restaurant $restaurant, ReplyWriter $writer): array
    {
        $town = $restaurant->municipality->label().', Oriental Mindoro';
        $lines = collect([
            $restaurant->address ? "Address: {$restaurant->address}, {$town}" : "Municipality: {$town}",
            $restaurant->contact_number ? "Phone: {$restaurant->contact_number}" : null,
            $restaurant->email ? "Email: {$restaurant->email}" : null,
            $restaurant->latitude !== null ? 'It’s pinned on the Explore Map.' : null,
        ])->filter()->map(fn (string $line) => "• {$line}")->implode("\n");

        $intro = match ($writer->lang()) {
            'tl' => "Narito kung saan matatagpuan ang {$restaurant->name}:",
            'tg' => "Ito ang location at contact ng {$restaurant->name}:",
            default => "Here’s where to find {$restaurant->name}:",
        };
        $missing = $restaurant->address === null ? match ($writer->lang()) {
            'tl' => "\nWala pang eksaktong address sa DineAI, bayan lang ang nakalista.",
            default => "\nThey haven’t added a street address to DineAI yet, only the municipality.",
        } : '';
        $noContact = $restaurant->contact_number === null && $restaurant->email === null
            ? "\nThey haven't listed a phone number or email on DineAI." : '';

        return $this->about($restaurant, "{$intro}\n{$lines}{$missing}{$noContact}", $writer);
    }

    /**
     * Opening hours, contact details, or a general summary, depending on the question.
     *
     * @return array<string, mixed>
     */
    public function information(Restaurant $restaurant, string $message, ReplyWriter $writer): array
    {
        $text = mb_strtolower($message);
        if (preg_match('/\b(open|close|closing|opening|hours|oras|bukas|sarado|schedule|nagbubukas|nagsasara)\b/u', $text)) {
            return $this->hours($restaurant, $writer);
        }
        if (preg_match('/\b(contact|phone|number|call|email|numero|tawag)\b/u', $text)) {
            return $this->location($restaurant, $writer);
        }
        if (preg_match('/\b(deliver|delivery|reserve|reservation|book|gcash|card|cash|wifi|parking|paradahan|aircon|takeout|take out|dine-in|function room|cater)\w*/u', $text)) {
            $contact = $restaurant->contact_number ? " You can ask them directly at {$restaurant->contact_number}." : ' They haven’t listed a phone number, so please check with the restaurant.';

            return $this->about($restaurant, match ($writer->lang()) {
                'tl' => "Hindi pa nakalagay sa DineAI ang detalyeng iyan para sa {$restaurant->name}.".($restaurant->contact_number ? " Pwede mo silang tawagan sa {$restaurant->contact_number}." : ''),
                default => "DineAI doesn’t store that detail for {$restaurant->name}.{$contact}",
            }, $writer);
        }

        return $this->summary($restaurant, $writer);
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(Restaurant $restaurant, ReplyWriter $writer): array
    {
        $dishes = $restaurant->menuItems()->available()->orderBy('price')->get();
        $rating = $restaurant->ratingSummary();
        $open = $restaurant->isOpenNow();
        $lines = collect([
            "{$restaurant->name} — {$restaurant->municipality->label()}".($restaurant->cuisine ? ", {$restaurant->cuisine}" : ''),
            $restaurant->address ? "Address: {$restaurant->address}" : null,
            $rating['average'] === null ? 'Not rated yet' : "Rating: {$rating['average']}★ from {$rating['count']} ".($rating['count'] === 1 ? 'review' : 'reviews'),
            $dishes->isEmpty() ? 'No available dishes listed yet' : 'Dishes: '.ReplyWriter::priceSpan($dishes->min('price'), $dishes->max('price')).' ('.$dishes->count().' available)',
            $dishes->isEmpty() ? null : 'Try: '.$dishes->take(3)->map(fn (MenuItem $dish) => "{$dish->name} (".ReplyWriter::price($dish->price).')')->implode(', '),
            match ($open) {
                true => 'Open right now',
                false => 'Closed right now',
                null => null,
            },
        ])->filter()->map(fn (string $line) => "• {$line}")->implode("\n");

        return $this->about($restaurant, $lines, $writer);
    }

    /**
     * @return array<string, mixed>
     */
    public function hours(Restaurant $restaurant, ReplyWriter $writer): array
    {
        if (empty($restaurant->opening_hours)) {
            $contact = $restaurant->contact_number ? " You can call them at {$restaurant->contact_number} to confirm." : '';

            return $this->about($restaurant, "{$restaurant->name} hasn't added its opening hours to DineAI yet.{$contact}", $writer);
        }

        $today = strtolower(now(OpeningHours::TIMEZONE)->format('D'));
        $schedule = collect(OpeningHours::schedule($restaurant->opening_hours));
        $todayEntry = $schedule->firstWhere('day', $today);
        $open = $restaurant->isOpenNow();
        $status = match ($open) {
            true => $writer->lang() === 'tl' ? ' Bukas sila ngayon.' : ' It is open right now.',
            false => $writer->lang() === 'tl' ? ' Sarado sila ngayon.' : ' It is closed right now.',
            null => '',
        };
        $week = $schedule->map(fn (array $day) => "• {$day['label']}: {$day['text']}")->implode("\n");

        return $this->about($restaurant, "{$restaurant->name} — today ({$todayEntry['label']}): {$todayEntry['text']}.{$status}\n{$week}", $writer);
    }

    /**
     * @param  list<int>  $categoryIds  food categories the customer asked about, if any
     * @return array<string, mixed>
     */
    public function menu(Restaurant $restaurant, ?float $maxPrice, ?string $budgetLabel, ReplyWriter $writer, array $categoryIds = []): array
    {
        $dishes = $restaurant->menuItems()->available()
            ->when($maxPrice !== null, fn ($items) => $items->where('price', '<=', $maxPrice))
            ->orderBy('price')
            ->get();
        // "May chicken ba sa …?": list the matching dishes when there are any, else the menu.
        $matching = $dishes->filter(fn (MenuItem $dish) => in_array($dish->food_category_id, $categoryIds, true));
        if ($matching->isNotEmpty()) {
            $dishes = $matching->values();
        }

        if ($dishes->isEmpty()) {
            return $this->about($restaurant, $maxPrice !== null
                ? "{$restaurant->name} has no available dishes {$budgetLabel}."
                : "{$restaurant->name} hasn't listed any available dishes on DineAI yet.", $writer);
        }

        $lines = $dishes->take(self::MENU_LINES)->map(fn (MenuItem $dish) => "• {$dish->name} — ".ReplyWriter::price($dish->price))->implode("\n");
        $more = $dishes->count() > self::MENU_LINES ? "\n…and ".($dishes->count() - self::MENU_LINES).' more on the restaurant page.' : '';
        $intro = match ($writer->lang()) {
            'tl' => "Mga available na ulam sa {$restaurant->name}".($maxPrice !== null ? ' '.str_replace('up to', 'hanggang', $budgetLabel) : '').':',
            default => "Available dishes at {$restaurant->name}".($maxPrice !== null ? " {$budgetLabel}" : '').':',
        };

        return $this->about($restaurant, "{$intro}\n{$lines}{$more}", $writer);
    }

    /**
     * @return array<string, mixed>
     */
    public function priceRange(Restaurant $restaurant, ReplyWriter $writer): array
    {
        $dishes = $restaurant->menuItems()->available()->orderBy('price')->get();
        if ($dishes->isEmpty()) {
            return $this->about($restaurant, "{$restaurant->name} hasn't listed any available dishes on DineAI yet.", $writer);
        }
        $cheapest = $dishes->first();
        $min = ReplyWriter::price($dishes->min('price'));
        $max = ReplyWriter::price($dishes->max('price'));
        $only = $dishes->count() === 1;

        return $this->about($restaurant, match (true) {
            $writer->lang() === 'tl' && $only => "Isa ang available na ulam sa {$restaurant->name}: {$cheapest->name} sa {$min}.",
            $writer->lang() === 'tl' && $min === $max => "{$min} ang lahat ng {$dishes->count()} available na ulam sa {$restaurant->name}, kasama ang {$cheapest->name}.",
            $writer->lang() === 'tl' => "Sa {$restaurant->name}, {$min} hanggang {$max} ang presyo ng ulam. Pinakamura ang {$cheapest->name} sa {$min}.",
            $only => "{$restaurant->name} lists one available dish: {$cheapest->name} at {$min}.",
            $min === $max => "All {$dishes->count()} available dishes at {$restaurant->name} cost {$min}, including {$cheapest->name}.",
            default => "Dishes at {$restaurant->name} range from {$min} to {$max}. The cheapest is {$cheapest->name} at {$min}.",
        }, $writer);
    }

    /**
     * @return array<string, mixed>
     */
    public function ratingOf(Restaurant $restaurant, ReplyWriter $writer): array
    {
        $rating = $restaurant->ratingSummary();
        $text = $rating['average'] === null
            ? match ($writer->lang()) {
                'tl' => "Wala pang review ang {$restaurant->name} sa DineAI.",
                default => "{$restaurant->name} is not rated yet — no customer reviews on DineAI so far.",
            }
        : match ($writer->lang()) {
            'tl' => "Ang {$restaurant->name} ay may {$rating['average']}★ mula sa {$rating['count']} review.",
            default => "{$restaurant->name} has {$rating['average']}★ from {$rating['count']} ".($rating['count'] === 1 ? 'review' : 'reviews').'.',
        };

        return $this->about($restaurant, $text, $writer);
    }

    // ------------------------------------------------------------------ several restaurants

    /**
     * @param  Collection<int, Restaurant>  $restaurants
     * @return array<string, mixed>
     */
    public function rankByRating(Collection $restaurants, ReplyWriter $writer): array
    {
        $rated = $restaurants->map(fn (Restaurant $restaurant) => ['restaurant' => $restaurant, 'rating' => $restaurant->ratingSummary()])
            ->sortByDesc(fn (array $row) => [$row['rating']['average'] ?? -1, $row['rating']['count']])
            ->values();

        $best = $rated->first(fn (array $row) => $row['rating']['average'] !== null);
        if ($best === null) {
            return ['reply' => match ($writer->lang()) {
                'tl' => 'Wala pang customer rating ang alinman sa mga ipinakita ko.',
                default => 'None of those restaurants have customer ratings yet, so I can’t rank them by rating.',
            }];
        }

        $lines = $rated->map(fn (array $row) => "• {$row['restaurant']->name}: ".($row['rating']['average'] === null ? 'not rated yet' : "{$row['rating']['average']}★ ({$row['rating']['count']} ".($row['rating']['count'] === 1 ? 'review' : 'reviews').')'))->implode("\n");
        $intro = match ($writer->lang()) {
            'tl' => "Pinakamataas ang rating ng {$best['restaurant']->name} ({$best['rating']['average']}★).",
            'tg' => "Highest rated ang {$best['restaurant']->name} with {$best['rating']['average']}★.",
            default => "{$best['restaurant']->name} has the highest rating ({$best['rating']['average']}★).",
        };

        return $this->about($best['restaurant'], "{$intro}\n{$lines}", $writer);
    }

    /**
     * @return array<string, mixed>
     */
    public function topRated(?Municipality $municipality, ReplyWriter $writer): array
    {
        $visible = fn (Builder $reviews) => $reviews->whereNull('hidden_at');
        $restaurants = Restaurant::query()->listed()->inSecondDistrict()
            ->when($municipality, fn (Builder $query) => $query->where('municipality', $municipality->value))
            ->whereHas('reviews', $visible)
            ->withCount(['reviews as visible_reviews' => $visible])
            ->withAvg(['reviews as visible_rating' => $visible], 'rating')
            ->orderByDesc('visible_rating')->orderByDesc('visible_reviews')
            ->limit(3)->get();

        $where = $municipality ? " in {$municipality->label()}" : '';
        if ($restaurants->isEmpty()) {
            return ['reply' => "No restaurant{$where} has customer ratings on DineAI yet."];
        }

        $lines = $restaurants->map(fn (Restaurant $r) => "• {$r->name} ({$r->municipality->label()}): ".round((float) $r->visible_rating, 1)."★ from {$r->visible_reviews} ".($r->visible_reviews === 1 ? 'review' : 'reviews'))->implode("\n");

        return $this->about($restaurants->first(), "Top-rated restaurants{$where} on DineAI:\n{$lines}", $writer);
    }

    /**
     * "Which one is cheaper / better / closer?" about the restaurants shown last.
     *
     * @param  Collection<int, Restaurant>  $restaurants  with available menu items loaded
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function comparePrevious(Collection $restaurants, array $filters, string $message, ReplyWriter $writer): array
    {
        $text = mb_strtolower($message);
        if (preg_match('/\b(rating|rated|better|best|masarap|reviews?|stars?)\b/u', $text)) {
            return $this->rankByRating($restaurants, $writer);
        }
        if (preg_match('/\b(closer|closest|nearest|near|malapit|layo|far)\b/u', $text)) {
            $towns = $restaurants->map(fn (Restaurant $r) => "{$r->name} ({$r->municipality->label()})")->all();

            return ['reply' => 'I don’t know your exact location, so I can’t say which is closer. They are in: '.ReplyWriter::join($towns).'. Share your location on the Discover page for distance estimates.'];
        }

        // Price: compare the cheapest dish that matches the search at each restaurant.
        $priced = $restaurants->map(function (Restaurant $restaurant) use ($filters) {
            $dishes = $restaurant->menuItems
                ->filter(fn (MenuItem $dish) => ($filters['category_ids'] ?? []) === [] || in_array($dish->food_category_id, $filters['category_ids'], true))
                ->filter(fn (MenuItem $dish) => ! isset($filters['max_price']) || (float) $dish->price <= $filters['max_price']);
            $dishes = $dishes->isEmpty() ? $restaurant->menuItems : $dishes;

            return ['restaurant' => $restaurant, 'dish' => $dishes->sortBy(fn (MenuItem $dish) => (float) $dish->price)->first()];
        })->filter(fn (array $row) => $row['dish'] !== null)->sortBy(fn (array $row) => (float) $row['dish']->price)->values();

        if ($priced->isEmpty()) {
            return ['reply' => 'None of those restaurants list available dishes right now, so I can’t compare prices.'];
        }
        $cheapest = $priced->first();
        $lines = $priced->map(fn (array $row) => "• {$row['restaurant']->name}: {$row['dish']->name} — ".ReplyWriter::price($row['dish']->price))->implode("\n");
        $intro = match ($writer->lang()) {
            'tl' => "Mas mura sa {$cheapest['restaurant']->name}: {$cheapest['dish']->name} sa ".ReplyWriter::price($cheapest['dish']->price).'.',
            'tg' => "Mas cheap sa {$cheapest['restaurant']->name}: {$cheapest['dish']->name} for ".ReplyWriter::price($cheapest['dish']->price).'.',
            default => "{$cheapest['restaurant']->name} is the cheaper option: {$cheapest['dish']->name} at ".ReplyWriter::price($cheapest['dish']->price).'.',
        };
        $tie = $priced->count() > 1 && (float) $priced[1]['dish']->price === (float) $cheapest['dish']->price ? "\n(It’s a tie on price.)" : '';

        return $this->about($cheapest['restaurant'], "{$intro}{$tie}\nCheapest matching dish at each:\n{$lines}", $writer);
    }

    /**
     * @param  Collection<int, Restaurant>  $restaurants
     * @return array<string, mixed>
     */
    public function compareRestaurants(Collection $restaurants, ReplyWriter $writer): array
    {
        $rows = $restaurants->take(3)->map(function (Restaurant $restaurant) {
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
            $prices = $row['price_range'] === null ? 'no dishes listed' : ReplyWriter::priceSpan($row['price_range']['min'], $row['price_range']['max']);
            $open = match ($row['is_open_now']) {
                true => 'open now',
                false => 'closed now',
                null => 'hours not provided',
            };

            return "• {$row['name']} ({$row['municipality_label']}): {$rating}; dishes {$prices}; {$open}";
        })->implode("\n");

        $intro = match ($writer->lang()) {
            'tl' => 'Narito ang paghahambing batay sa records ng DineAI:',
            default => "Here's how they compare, from DineAI's records:",
        };

        return ['reply' => "{$intro}\n{$lines}", 'comparison' => $rows->all()];
    }

    // ------------------------------------------------------------------ dishes and food

    /**
     * @param  list<int>  $restaurantIds  limit to these restaurants (e.g. the ones just shown); empty = all
     * @return array<string, mixed>
     */
    public function dishPrices(ChatQuery $query, array $restaurantIds, ReplyWriter $writer): array
    {
        $dishes = $query->dishes;
        if ($dishes->isEmpty() && $query->mentionedDishes !== []) {
            $dishes = $this->findDishes($query->mentionedDishes);
        }
        $scoped = $restaurantIds === [] ? $dishes : $dishes->filter(fn (MenuItem $dish) => in_array($dish->restaurant_id, $restaurantIds, true));
        $dishes = ($scoped->isEmpty() ? $dishes : $scoped)
            ->when($query->municipality, fn (Collection $items) => $items->filter(fn (MenuItem $dish) => $dish->restaurant->municipality === $query->municipality))
            ->when($query->maxPrice !== null && ! $query->assumedBudget, fn (Collection $items) => $items->filter(fn (MenuItem $dish) => (float) $dish->price <= $query->maxPrice))
            ->sortBy(fn (MenuItem $dish) => (float) $dish->price)
            ->values();

        $names = $query->keywords !== [] ? $query->keywords : $query->mentionedDishes;
        if ($dishes->isEmpty()) {
            return ['reply' => 'I couldn’t find “'.implode('”, “', $names).'” with those conditions on DineAI. Try another municipality or a higher budget.'];
        }

        $lines = $dishes->take(self::PRICE_LINES)
            ->map(fn (MenuItem $dish) => "• {$dish->name} — ".ReplyWriter::price($dish->price)." at {$dish->restaurant->name} ({$dish->restaurant->municipality->label()})")
            ->implode("\n");
        $intro = match ($writer->lang()) {
            'tl' => 'Mga presyo sa DineAI para sa “'.implode('”, “', $names).'”:',
            default => 'Prices listed on DineAI for “'.implode('”, “', $names).'”:',
        };

        return [
            'reply' => "{$intro}\n{$lines}",
            'dishes' => $this->dishCards($dishes->take(self::PRICE_LINES)),
        ];
    }

    /**
     * "What is kinilaw?", "Ramen vs udon?": general background, plus where DineAI's
     * listings actually serve it. No restaurant search is changed.
     *
     * @return array<string, mixed>
     */
    public function foodInformation(ChatQuery $query, string $message, ReplyWriter $writer): array
    {
        $lang = $writer->lang() === 'tl' ? 'tl' : 'en';
        $names = array_values(array_unique($query->mentionedDishes));
        if ($names === [] && $query->dishes->isNotEmpty()) {
            $dish = $query->dishes->first();
            $about = $dish->description ? " The restaurant describes it as: “{$dish->description}”." : '';

            return [
                'reply' => "{$dish->name} is on the menu at {$dish->restaurant->name} ({$dish->restaurant->municipality->label()}) for ".ReplyWriter::price($dish->price).".{$about}",
                'dishes' => $this->dishCards($query->dishes->take(self::PRICE_LINES)),
            ];
        }
        if ($names === []) {
            return ['reply' => match ($writer->lang()) {
                'tl' => 'Anong pagkain ang gusto mong malaman? Halimbawa: “Ano ang kinilaw?”',
                default => 'Which dish would you like to know about? For example: “What is kinilaw?”',
            }];
        }

        $known = collect($names)->map(fn (string $name) => FoodGlossary::describe($name, $lang))->filter()->values();
        $parts = [];
        if ($known->count() >= 2) {
            $parts[] = match ($writer->lang()) {
                'tl' => 'Ganito ang pagkakaiba nila:',
                default => 'Here’s how they differ:',
            };
            foreach ($known as $dish) {
                $parts[] = "• {$dish['name']} ({$dish['origin']}): {$dish['description']}.";
            }
        } elseif ($known->count() === 1) {
            $dish = $known->first();
            $parts[] = match ($writer->lang()) {
                'tl' => "Ang {$dish['name']} ({$dish['origin']}) ay {$dish['description']}.",
                default => "{$dish['name']} ({$dish['origin']}) is {$dish['description']}.",
            };
        } else {
            $parts[] = 'I don’t have background information about “'.implode('”, “', $names).'”.';
        }

        // Where it is actually available, from live menu records.
        $available = $this->findDishes($names);
        if ($available->isNotEmpty()) {
            $where = $available->take(3)->map(fn (MenuItem $dish) => "{$dish->name} at {$dish->restaurant->name} (".ReplyWriter::price($dish->price).')')->all();
            $parts[] = match ($writer->lang()) {
                'tl' => 'Sa DineAI, mayroon nito: '.ReplyWriter::join($where, 'tl').'.',
                default => 'On DineAI you can find '.ReplyWriter::join($where).'.',
            };
        } else {
            $parts[] = match ($writer->lang()) {
                'tl' => 'Wala pang kainan sa DineAI na naglista nito sa menu.',
                default => 'None of the restaurants on DineAI list it on their menu right now.',
            };
        }

        return ['reply' => implode("\n", $parts), 'dishes' => $this->dishCards($available->take(3))];
    }

    /**
     * Available dishes of listed restaurants whose name contains any of the words.
     *
     * @param  list<string>  $words
     * @return Collection<int, MenuItem>
     */
    private function findDishes(array $words): Collection
    {
        if ($words === []) {
            return collect();
        }

        return MenuItem::query()->available()
            ->where(fn (Builder $dish) => collect($words)->each(fn (string $word) => $dish->orWhere('name', 'like', '%'.addcslashes($word, '%_\\').'%')))
            ->whereHas('restaurant', fn (Builder $restaurant) => $restaurant->listed()->inSecondDistrict())
            ->with('restaurant')
            ->orderBy('price')
            ->limit(self::PRICE_LINES)
            ->get();
    }

    /**
     * @param  Collection<int, MenuItem>  $dishes
     * @return list<array<string, mixed>>
     */
    private function dishCards(Collection $dishes): array
    {
        return $dishes->map(fn (MenuItem $dish) => [
            'id' => $dish->id,
            'name' => $dish->name,
            'price' => (float) $dish->price,
            'restaurant' => ['id' => $dish->restaurant->id, 'name' => $dish->restaurant->name, 'municipality_label' => $dish->restaurant->municipality->label()],
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function about(Restaurant $restaurant, string $reply, ReplyWriter $writer): array
    {
        return [
            'reply' => $reply,
            'restaurant' => ['id' => $restaurant->id, 'name' => $restaurant->name],
            'suggestions' => match ($writer->lang()) {
                'tl' => ["Ano ang menu ng {$restaurant->name}?", "Bukas pa ba ang {$restaurant->name}?", "Saan ang {$restaurant->name}?"],
                default => ["What's on the menu at {$restaurant->name}?", "Is {$restaurant->name} open now?", "Where is {$restaurant->name}?"],
            },
        ];
    }
}
