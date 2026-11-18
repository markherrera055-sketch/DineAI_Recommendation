<?php

namespace App\Services\IntentModel;

/**
 * PHP port of dineai_nlp.EntityExtractor (without restaurant names, which the AI service
 * never received: Laravel matches them against the live database).
 *
 * The word lists come from the model bundle (nlp.json, written by export_model.py from
 * dineai_nlp.py), and every regular expression below is the Python original, translated by
 * PythonText::regex(). The install self-test and the parity tests compare the output
 * with Python's for every message.
 */
final class EntityExtractor
{
    private const AMOUNT = '(?:₱|php|p)?\s*(\d{2,5}(?:\.\d{1,2})?)\s*(?:pesos?|php|piso)?';

    private const NOT_TIME = '(?!\s*(?:am|pm|a\.m|p\.m|ng (?:gabi|umaga|hapon|tanghali)|o\'?clock|:\d|mins?|minutes?|minuto|km|kms|hrs?|hours?|oras|stars?|years?|taon|tao|people|persons?|pax|katao))';

    private const LIMIT_WORDS = '\b(?:under|below|less than|cheaper than|max(?:imum)?|up to|within|not more than|no more than|'
        .'hanggang|hindi lalagpas(?: sa| ng)?|di lalagpas(?: sa| ng)?|hindi hihigit(?: sa)?|wala pang|'
        .'pasok sa|kasya sa|budget(?: ko| namin| is| of)?(?: ay| lang| ay nasa| nasa)?|around|about|'
        .'mga|nasa|for|sa halagang|worth|only|lang ang|abot ng|sapat na ba ang|kasya ba ang)\s*';

    private const NEAR_ME = '\b(near me|nearby|around here|close to me|malapit sa akin|malapit dito|malapit lang|dito lang|pinakamalapit|nearest)\b';

    private const OPEN_NOW = '\b(open now|open today|still open|bukas pa|open right now|open pa|bukas ngayon|bukas na ba)\b';

    private const INFORMAL = [['dont', "don't"], ['cant', "can't"], ['im', "i'm"], ['doesnt', "doesn't"]];

    /** Dietary preferences whose words are removed before looking for foods ("no pork" is not a pork craving). */
    private const SCRUBBED_DIETARY = ['no_pork', 'vegetarian', 'allergy', 'not_spicy'];

    private string $towns;

    private string $outside;

    /** @var array<string, string> */
    private array $categories = [];

    private string $dishes;

    /** @var array<string, string> */
    private array $cuisines = [];

    /** @var array<string, string> */
    private array $dietary = [];

    /** @var array<string, string> */
    private array $meals = [];

    /** @var array<string, true> */
    private array $supportedDietary;

    /**
     * @param  array<string, mixed>  $nlp  the bundle's nlp.json
     */
    public function __construct(private TextCleaner $cleaner, private array $nlp)
    {
        $this->towns = self::phraseRegex($nlp['supported_municipalities']);
        $this->outside = self::phraseRegex($nlp['outside_areas']);
        foreach ($nlp['category_synonyms'] as $slug => $words) {
            $this->categories[(string) $slug] = self::phraseRegex($words);
        }
        $this->dishes = self::phraseRegex($nlp['dish_words']);
        foreach ($nlp['cuisine_words'] as $name => $words) {
            $this->cuisines[(string) $name] = self::phraseRegex($words);
        }
        foreach ($nlp['dietary_words'] as $name => $words) {
            $this->dietary[(string) $name] = self::phraseRegex($words);
        }
        foreach ($nlp['meal_time_words'] as $name => $words) {
            $this->meals[(string) $name] = self::phraseRegex($words);
        }
        $this->supportedDietary = array_fill_keys($nlp['supported_dietary'], true);
    }

    /**
     * _phrase_regex(): longest phrase first, not inside a longer word or hyphenated word.
     *
     * @param  list<string>  $phrases
     */
    private static function phraseRegex(array $phrases): string
    {
        $unique = array_values(array_unique($phrases));
        usort($unique, fn (string $a, string $b) => PythonText::length($b) <=> PythonText::length($a));

        return '(?<![\w-])('.implode('|', array_map(PythonText::escape(...), $unique)).')(?![\w-])';
    }

    /** EntityExtractor._normalize(). */
    public function normalize(string $text): string
    {
        $py = $this->cleaner->python();
        $text = $this->cleaner->baseNormalize($text);
        $text = $py->sub('(\d),(\d{3})\b', '$1$2', $text);
        $text = $py->sub('\b(mag|taga|pang|pam|maka)-(?=[a-z])', '$1 ', $text);
        foreach (self::INFORMAL as [$informal, $formal]) {
            $text = $py->sub('\b'.$informal.'\b', $formal, $text);
        }
        foreach ($this->nlp['number_words'] as [$pattern, $value]) {
            $text = $py->sub('\b'.$pattern.'(?=\s|$|[^\w])(\s*(?:pesos?|piso))?', $value.' pesos', $text);
        }

        return $py->sub('\s+', ' ', $text);
    }

    /**
     * EntityExtractor._budget().
     *
     * @return array{0: float|null, 1: float|null, 2: string|null, 3: bool}
     */
    private function budget(string $text): array
    {
        $py = $this->cleaner->python();

        $range = $py->search('(?:between\s+)?'.self::AMOUNT.'\s*(?:-|to|hanggang|and|at)\s*'.self::AMOUNT.self::NOT_TIME, $text);
        if ($range !== null && $py->search('₱|php|pesos?|piso|budget|price|presyo|between|range', $text) !== null) {
            $amounts = [$py->toFloat($range[1]), $py->toFloat($range[2])];
            sort($amounts);
            [$low, $high] = $amounts;
            if ($low >= 20 && $low < $high) {
                return [$low, $high, '₱'.PythonText::formatG($low).'–₱'.PythonText::formatG($high), false];
            }
        }

        $limit = $py->search(self::LIMIT_WORDS.self::AMOUNT.self::NOT_TIME, $text)
            ?? $py->search('(?:₱|php\s?|\bp)(\d{2,5}(?:\.\d{1,2})?)\b'.self::NOT_TIME, $text)
            ?? $py->search('\b(\d{2,5})\s*(?:pesos?|php|piso)\b', $text)
            ?? $py->search('\b(\d{2,5})\s*(?:lang|lng|only|max|budget)\b'.self::NOT_TIME, $text);
        if ($limit !== null) {
            $value = $py->toFloat($limit[1]);
            if ($value >= 20) {
                return [null, $value, 'up to ₱'.PythonText::formatG($value), false];
            }
        }

        // An explicit peso sign makes any amount a price; without one, small numbers are counts or times.
        $tiny = $py->search('(?:₱|php\s?)(\d{1,2}(?:\.\d{1,2})?)\b'.self::NOT_TIME, $text);
        if ($tiny !== null && $py->toFloat($tiny[1]) > 0) {
            $value = $py->toFloat($tiny[1]);

            return [null, $value, 'up to ₱'.PythonText::formatG($value), false];
        }

        if ($py->search('(?<![\w-])'.$this->nlp['cheap_words'].'(?![\w-])', $text) !== null) {
            $limitValue = (float) $this->nlp['cheap_limit'];

            return [null, $limitValue, 'up to ₱'.PythonText::formatG($limitValue), true];
        }

        return [null, null, null, false];
    }

    /**
     * EntityExtractor.extract(message).as_dict(compact=False), without "restaurants".
     *
     * @return array{municipality: string|null, outside_area: string|null, near_me: bool, open_now: bool, max_price: float|null, min_price: float|null, budget_label: string|null, assumed_budget: bool, food_categories: list<string>, dishes: list<string>, cuisines: list<string>, dietary: list<string>, unsupported_dietary: list<string>, meal_time: string|null}
     */
    public function extract(string $message): array
    {
        $py = $this->cleaner->python();
        $text = $this->normalize($message);

        $town = $py->search($this->towns, $text);
        $outside = $py->search($this->outside, $text);
        [$minPrice, $maxPrice, $budgetLabel, $assumedBudget] = $this->budget($text);

        $dietary = [];
        $unsupportedDietary = [];
        $scrubbed = $text;
        foreach ($this->dietary as $name => $regex) {
            if ($py->search($regex, $scrubbed) === null) {
                continue;
            }
            if (isset($this->supportedDietary[$name])) {
                $dietary[] = $name;
            } else {
                $unsupportedDietary[] = $name;
            }
            if (in_array($name, self::SCRUBBED_DIETARY, true)) {
                $scrubbed = $py->sub($regex, ' ', $scrubbed);
            }
        }
        if (in_array('not_spicy', $unsupportedDietary, true) && in_array('spicy', $dietary, true)) {
            array_splice($dietary, array_search('spicy', $dietary, true), 1);
        }

        $categories = [];
        foreach ($this->categories as $slug => $regex) {
            if ($slug === 'healthy-food' && in_array('healthy', $dietary, true)) {
                continue;
            }
            if ($py->search($regex, $scrubbed) !== null) {
                $categories[] = $slug;
            }
        }

        $dishes = array_values(array_unique($py->findAll($this->dishes, $scrubbed, 1)));
        sort($dishes, SORT_STRING);

        $cuisines = [];
        foreach ($this->cuisines as $name => $regex) {
            if ($py->search($regex, $text) !== null) {
                $cuisines[] = $name;
            }
        }

        $mealTime = null;
        foreach ($this->meals as $name => $regex) {
            if ($py->search($regex, $text) !== null) {
                $mealTime = $name;
                break;
            }
        }

        return [
            'municipality' => $town[1] ?? null,
            'outside_area' => $outside !== null ? PythonText::title($outside[1]) : null,
            'near_me' => $py->search(self::NEAR_ME, $text) !== null,
            'open_now' => $py->search(self::OPEN_NOW, $text) !== null,
            'max_price' => $maxPrice,
            'min_price' => $minPrice,
            'budget_label' => $budgetLabel,
            'assumed_budget' => $assumedBudget,
            'food_categories' => $categories,
            'dishes' => $dishes,
            'cuisines' => $cuisines,
            'dietary' => $dietary,
            'unsupported_dietary' => $unsupportedDietary,
            'meal_time' => $mealTime,
        ];
    }
}
