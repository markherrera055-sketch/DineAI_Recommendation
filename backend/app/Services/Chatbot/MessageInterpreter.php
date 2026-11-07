<?php

namespace App\Services\Chatbot;

use App\Enums\FoodAttribute;
use App\Enums\Municipality;
use App\Models\FoodCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Turns a free-text chat message into a ChatQuery using rules and the database:
 * municipalities, food categories (managed by administrators), restaurant names and
 * dish names are all matched against stored records, so nothing is guessed.
 *
 * Budget phrases: "under ₱150", "below 200", "₱100-₱200", "around 250" (taken as up to
 * 250), "cheap"/"affordable"/"mura" (taken as ₱150 or less, and the reply says so).
 */
class MessageInterpreter
{
    public const CHEAP_LIMIT = 150.0;

    /**
     * Places customers may ask about that DineAI doesn't cover.
     */
    private const OUTSIDE_AREAS = [
        'calapan', 'pola', 'naujan', 'victoria', 'socorro', 'puerto galera', 'baco', 'san teodoro',
        'manila', 'batangas', 'occidental mindoro', 'san jose', 'mamburao',
    ];

    /**
     * Extra words for the seeded categories. Applied only while that category exists.
     *
     * @var array<string, list<string>>
     */
    private const CATEGORY_SYNONYMS = [
        'filipino-food' => ['filipino', 'pinoy', 'lutong bahay', 'local food', 'ulam'],
        'chicken' => ['chicken', 'inasal', 'manok', 'wings', 'fried chicken'],
        'seafood' => ['seafood', 'seafoods', 'fish', 'shrimp', 'prawn', 'crab', 'squid', 'tuna', 'bangus', 'tilapia', 'shellfish', 'isda', 'hipon'],
        'pork' => ['pork', 'lechon', 'liempo', 'sisig', 'baboy'],
        'beef' => ['beef', 'steak', 'baka', 'bulalo'],
        'noodles-and-pasta' => ['noodle', 'noodles', 'pasta', 'pancit', 'spaghetti', 'ramen', 'mami', 'lomi', 'bihon', 'canton'],
        'rice-meals' => ['rice meal', 'rice meals', 'silog', 'tapsilog', 'rice bowl', 'kanin'],
        'vegetables' => ['vegetable', 'vegetables', 'veggie', 'veggies', 'gulay'],
        'healthy-food' => ['healthy', 'salad', 'diet', 'low calorie'],
        'desserts' => ['dessert', 'desserts', 'halo-halo', 'halo halo', 'cake', 'ice cream', 'leche flan', 'sweets'],
        'snacks' => ['snack', 'snacks', 'merienda', 'fries', 'siomai', 'turon'],
        'cafe-and-drinks' => ['coffee', 'cafe', 'café', 'tea', 'milk tea', 'drinks', 'juice', 'shake', 'kape'],
    ];

    /**
     * @var array<string, list<string>>
     */
    private const ATTRIBUTE_WORDS = [
        'spicy' => ['spicy', 'maanghang', 'hot and spicy'],
        'vegetarian' => ['vegetarian', 'meatless', 'vegan', 'no meat'],
        'no_pork' => ['no pork', 'pork-free', 'pork free', 'halal', 'without pork'],
        'for_sharing' => ['sharing', 'for sharing', 'group', 'barkada', 'platter', 'for the family'],
        'kid_friendly' => ['kids', 'kid-friendly', 'kid friendly', 'children', 'for my kids'],
    ];

    /**
     * Words that never describe a dish, so they are not searched for.
     */
    private const STOPWORDS = [
        'a', 'an', 'the', 'i', 'im', 'me', 'my', 'we', 'us', 'our', 'you', 'your', 'is', 'are', 'was', 'be', 'it', 'its',
        'and', 'or', 'but', 'with', 'without', 'for', 'of', 'to', 'in', 'at', 'on', 'from', 'by', 'near', 'nearby', 'around',
        'want', 'wanna', 'would', 'like', 'love', 'craving', 'crave', 'find', 'show', 'give', 'get', 'need', 'looking', 'look',
        'some', 'something', 'anything', 'any', 'place', 'places', 'restaurant', 'restaurants', 'resto', 'food', 'foods', 'eat',
        'eating', 'meal', 'meals', 'dish', 'dishes', 'good', 'best', 'great', 'nice', 'tasty', 'delicious', 'recommend',
        'recommendation', 'recommendations', 'suggest', 'please', 'pls', 'can', 'could', 'should', 'what', 'where', 'which',
        'who', 'how', 'much', 'many', 'there', 'here', 'today', 'tonight', 'now', 'open', 'opened', 'close', 'closed', 'hours',
        'time', 'under', 'below', 'less', 'than', 'cheap', 'cheaper', 'cheapest', 'affordable', 'budget', 'price', 'prices',
        'pesos', 'peso', 'php', 'max', 'maximum', 'within', 'about', 'only', 'also', 'more', 'most', 'that', 'this', 'these',
        'those', 'do', 'does', 'have', 'has', 'serve', 'serves', 'menu', 'compare', 'versus', 'vs', 'between', 'difference',
        'better', 'lunch', 'dinner', 'breakfast', 'merienda', 'oriental', 'mindoro', 'district', 'town', 'area', 'located',
        'location', 'address', 'contact', 'number', 'phone', 'call', 'tell', 'know', 'hi', 'hello', 'hey', 'thanks', 'thank',
        'ako', 'ko', 'gusto', 'saan', 'ano', 'ng', 'sa', 'na', 'ang', 'mga', 'mura', 'masarap', 'kain', 'kumain', 'po', 'yung',
        'magkano', 'bukas', 'malapit', 'dito', 'meron', 'may', 'kainan', 'pagkain', 'go', 'try', 'new', 'same', 'other',
        'up', 'not', 'just', 'really', 'very', 'so', 'too', 'family', 'friends', 'friend', 'date', 'kids', 'group',
    ];

    public function interpret(string $message): ChatQuery
    {
        $text = $this->normalize($message);

        [$maxPrice, $budgetLabel, $assumedBudget] = $this->budget($text);
        [$categoryIds, $categoryNames, $categoryWords] = $this->categories($text);
        $restaurants = $this->restaurants($text);
        [$dishes, $keywords, $unmatched] = $this->dishes($text, $categoryWords, $restaurants);

        return new ChatQuery(
            intent: $this->intent($text, $restaurants),
            maxPrice: $maxPrice,
            budgetLabel: $budgetLabel,
            assumedBudget: $assumedBudget,
            municipality: $this->municipality($text),
            outsideArea: $this->outsideArea($text),
            nearMe: (bool) preg_match('/\b(near me|nearby|around here|close to me|malapit)\b/u', $text),
            openNow: (bool) preg_match('/\b(open now|open today|still open|bukas pa|open right now)\b/u', $text),
            categoryIds: $categoryIds,
            categoryNames: $categoryNames,
            foodAttributes: $this->attributes($text),
            restaurants: $restaurants,
            dishes: $dishes,
            keywords: $keywords,
            unmatchedWords: $unmatched,
        );
    }

    private function normalize(string $message): string
    {
        // "₱1,000" → "₱1000" before punctuation is stripped.
        $text = preg_replace('/(\d),(\d{3})\b/', '$1$2', Str::of($message)->lower()->squish()->limit(500, '')->toString());

        return preg_replace('/[^\p{L}\p{N}₱\s\-.\']/u', ' ', $text);
    }

    /**
     * @return array{0: float|null, 1: string|null, 2: bool}
     */
    private function budget(string $text): array
    {
        $amount = '(?:₱|php|p)?\s*(\d{2,5}(?:\.\d{1,2})?)';

        if (preg_match("/{$amount}\s*(?:-|–|to)\s*{$amount}/u", $text, $range)) {
            $high = (float) max($range[1], $range[2]);

            return [$high, '₱'.self::amount((float) min($range[1], $range[2])).'–₱'.self::amount($high), false];
        }

        if (preg_match("/\b(?:under|below|less than|cheaper than|max(?:imum)?|up to|within|not more than|hanggang|budget(?: of| is)?|around|about)\s*{$amount}/u", $text, $limit)
            || preg_match('/(?:₱|php\s?)(\d{2,5}(?:\.\d{1,2})?)/u', $text, $limit)
            || preg_match('/\b(\d{2,5})\s*(?:pesos?|php)\b/u', $text, $limit)) {
            $value = (float) $limit[1];

            return [$value, 'up to ₱'.self::amount($value), false];
        }

        if (preg_match('/\b(cheap|cheapest|affordable|budget|budget-friendly|mura|tipid)\b/u', $text)) {
            return [self::CHEAP_LIMIT, 'up to ₱'.self::amount(self::CHEAP_LIMIT), true];
        }

        return [null, null, false];
    }

    private function municipality(string $text): ?Municipality
    {
        foreach (Municipality::secondDistrict() as $municipality) {
            if (preg_match('/\b'.$municipality->value.'\b/u', $text)) {
                return $municipality;
            }
        }

        return null;
    }

    private function outsideArea(string $text): ?string
    {
        foreach (self::OUTSIDE_AREAS as $area) {
            if (preg_match('/\b'.preg_quote($area, '/').'\b/u', $text)) {
                return Str::title($area);
            }
        }

        return null;
    }

    /**
     * @return array{0: list<int>, 1: array<int, string>, 2: list<string>}
     */
    private function categories(string $text): array
    {
        $ids = [];
        $names = [];
        $words = [];

        foreach (FoodCategory::query()->orderBy('id')->get() as $category) {
            $terms = collect(self::CATEGORY_SYNONYMS[$category->slug] ?? [])
                ->push(Str::lower($category->name))
                ->merge(collect(preg_split('/\s+/', Str::lower($category->name)))->filter(fn (string $word) => mb_strlen($word) >= 4 && ! in_array($word, ['food', 'meals', 'drinks'], true)))
                ->unique();

            foreach ($terms as $term) {
                if (preg_match('/\b'.preg_quote($term, '/').'\b/u', $text)) {
                    $ids[] = $category->id;
                    $names[$category->id] = $category->name;
                    $words = [...$words, ...explode(' ', $term)];
                    break;
                }
            }
        }

        return [$ids, $names, array_values(array_unique($words))];
    }

    /**
     * @return list<string>
     */
    private function attributes(string $text): array
    {
        $found = [];

        foreach (self::ATTRIBUTE_WORDS as $attribute => $phrases) {
            foreach ($phrases as $phrase) {
                if (preg_match('/\b'.preg_quote($phrase, '/').'\b/u', $text)) {
                    $found[] = FoodAttribute::from($attribute)->value;
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * Listed restaurants whose name appears in the message.
     *
     * @return Collection<int, Restaurant>
     */
    private function restaurants(string $text): Collection
    {
        return Restaurant::query()
            ->listed()
            ->inSecondDistrict()
            ->orderByRaw('length(name) desc')
            ->get()
            ->filter(function (Restaurant $restaurant) use ($text) {
                $name = $this->normalize($restaurant->name);

                return mb_strlen($name) >= 3 && preg_match('/\b'.preg_quote($name, '/').'\b/u', $text);
            })
            ->values();
    }

    /**
     * Available dishes of listed restaurants matching the message's remaining words.
     *
     * @param  list<string>  $categoryWords
     * @param  Collection<int, Restaurant>  $restaurants
     * @return array{0: Collection<int, MenuItem>, 1: list<string>, 2: list<string>}
     */
    private function dishes(string $text, array $categoryWords, Collection $restaurants): array
    {
        $ignored = [
            ...self::STOPWORDS,
            ...$categoryWords,
            ...Municipality::secondDistrictValues(),
            ...collect(self::OUTSIDE_AREAS)->flatMap(fn (string $area) => explode(' ', $area))->all(),
            ...collect(self::ATTRIBUTE_WORDS)->flatten()->flatMap(fn (string $phrase) => explode(' ', $phrase))->all(),
            ...$restaurants->flatMap(fn (Restaurant $restaurant) => explode(' ', $this->normalize($restaurant->name)))->all(),
        ];

        $words = collect(preg_split('/[\s\-]+/u', $text))
            ->map(fn (string $word) => trim($word, ".'"))
            ->filter(fn (string $word) => mb_strlen($word) >= 3 && ! is_numeric(ltrim($word, '₱')) && ! in_array($word, $ignored, true))
            ->unique()
            ->values();

        $dishes = collect();
        $keywords = [];
        $unmatched = [];

        foreach ($words as $word) {
            $like = '%'.addcslashes($word, '%_\\').'%';
            $matches = MenuItem::query()
                ->available()
                ->where(fn (Builder $dish) => $dish->where('name', 'like', $like)->orWhere('description', 'like', $like))
                ->whereHas('restaurant', fn (Builder $restaurant) => $restaurant->listed()->inSecondDistrict())
                ->with(['restaurant', 'category'])
                ->orderBy('price')
                ->limit(20)
                ->get();

            if ($matches->isNotEmpty()) {
                $keywords[] = $word;
                $dishes = $dishes->merge($matches);
            } else {
                $unmatched[] = $word;
            }
        }

        return [$dishes->unique('id')->values(), $keywords, $unmatched];
    }

    /**
     * @param  Collection<int, Restaurant>  $restaurants
     */
    private function intent(string $text, Collection $restaurants): string
    {
        $named = $restaurants->count();

        return match (true) {
            $named >= 1 && (bool) preg_match('/\b(compare|versus|vs|difference between|better)\b/u', $text) => ChatQuery::INTENT_COMPARE,
            (bool) preg_match('/\b(compare|versus|vs)\b/u', $text) => ChatQuery::INTENT_COMPARE,
            $named >= 1 && (bool) preg_match('/\b(hours|open|close|closing|opening|oras|bukas|schedule)\b/u', $text) => ChatQuery::INTENT_HOURS,
            $named >= 1 && (bool) preg_match('/\b(contact|phone|number|call|email|address|where is|located|location|directions)\b/u', $text) => ChatQuery::INTENT_CONTACT,
            $named >= 1 && (bool) preg_match('/\b(menu|serve|serves|dishes|what can i (eat|order)|offer)\b/u', $text) => ChatQuery::INTENT_MENU,
            (bool) preg_match('/\b(how much|price of|magkano|cost of|presyo)\b/u', $text) => ChatQuery::INTENT_PRICE,
            $named === 1 && mb_strlen($text) <= 60 => ChatQuery::INTENT_MENU,
            (bool) preg_match('/^(thanks|thank you|salamat|ty)\b/u', $text) => ChatQuery::INTENT_THANKS,
            (bool) preg_match('/\b(help|what can you do|how does this work|how do you work)\b/u', $text) => ChatQuery::INTENT_HELP,
            (bool) preg_match('/^(hi|hello|hey|good (morning|afternoon|evening)|kumusta|musta)\b/u', $text) && mb_strlen($text) <= 30 => ChatQuery::INTENT_GREETING,
            default => ChatQuery::INTENT_RECOMMEND,
        };
    }

    private static function amount(float $value): string
    {
        return floor($value) == $value ? number_format($value) : number_format($value, 2);
    }
}
