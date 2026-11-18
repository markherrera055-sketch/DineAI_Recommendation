<?php

namespace App\Services\Chatbot;

/**
 * Writes the assistant's replies in the customer's language (English, Tagalog or
 * Taglish), with several phrasings per situation so answers don't sound canned.
 *
 * It only words the reply. Every restaurant, dish, price, rating, address and hour
 * placed into it comes from the database; the phrases themselves never state facts
 * about restaurants. No external language model is involved.
 */
final class ReplyWriter
{
    private const PHRASES = [
        'greet' => [
            'en' => ['Hello{name}! Welcome to DineAI. Looking for something delicious today? Tell me what you’re craving, your budget, or which town you’re in, and I’ll find restaurants for you.',
                'Hi{name}! I’m DineAI, your food assistant for the 2nd District of Oriental Mindoro. What are you in the mood for?',
                'Hey{name}! Hungry? I can recommend restaurants and dishes based on your taste, budget and location.'],
            'tl' => ['Kumusta{name}! Ako si DineAI. Ano ang gusto mong kainin ngayon? Sabihin mo lang ang trip mo, budget, o kung saang bayan ka, at hahanapan kita ng kainan.',
                'Magandang araw{name}! Handa akong tumulong maghanap ng masarap na kainan dito sa ikalawang distrito ng Oriental Mindoro. Ano ang hanap mo?'],
            'tg' => ['Hi{name}! Ako si DineAI. Ano ang craving mo today? Sabihin mo lang ang food, budget o town mo, and I’ll find restaurants for you.',
                'Hello{name}! Gutom ka na ba? Tell me what you want to eat and saan ka, hahanapan kita.'],
        ],
        'greet_again' => [
            'en' => ['Hi again{name}! We were looking at {criteria}. Want to continue, or try something new?'],
            'tl' => ['Uy, balik ka{name}! Naghahanap tayo kanina ng {criteria}. Ituloy natin, o iba naman?'],
            'tg' => ['Hi again{name}! Last time we were checking {criteria}. Continue ba natin or iba naman?'],
        ],
        'goodbye' => [
            'en' => ['Enjoy your meal! Come back anytime you’re hungry.', 'Goodbye! I hope you find something delicious.', 'Take care, and enjoy your food!'],
            'tl' => ['Sige, ingat! Masarap na kainan sa’yo. Balik ka lang kapag gutom ka ulit.', 'Paalam! Sana masarapan ka sa kakainin mo.'],
            'tg' => ['Sige, enjoy your meal! Balik ka lang anytime.', 'Bye! Sana masarapan ka sa food mo.'],
        ],
        'thanks' => [
            'en' => ['You’re welcome! Anything else you’d like to find?', 'Happy to help! Let me know if you want more options.', 'Anytime! Enjoy your meal.'],
            'tl' => ['Walang anuman! May iba ka pa bang gustong hanapin?', 'Masaya akong makatulong! Sabihin mo lang kung may kailangan ka pa.'],
            'tg' => ['You’re welcome! May iba ka pa bang gustong i-check?', 'No problem! Sabihin mo lang kung need mo pa ng options.'],
        ],
        'ask_municipality' => [
            'en' => ['Of course! Which municipality would you prefer? I cover Bansud, Bongabong, Bulalacao, Gloria, Mansalay, Pinamalayan and Roxas.',
                'Sure! Where would you like to eat? Pick a town: Bansud, Bongabong, Bulalacao, Gloria, Mansalay, Pinamalayan or Roxas.'],
            'tl' => ['Sige! Saang bayan mo gusto? Sakop ko ang Bansud, Bongabong, Bulalacao, Gloria, Mansalay, Pinamalayan at Roxas.',
                'Oo naman! Saan mo gustong kumain? Pumili ka: Bansud, Bongabong, Bulalacao, Gloria, Mansalay, Pinamalayan o Roxas.'],
            'tg' => ['Sure! Saang town mo gusto? Covered ko ang Bansud, Bongabong, Bulalacao, Gloria, Mansalay, Pinamalayan at Roxas.'],
        ],
        'search_new' => [
            'en' => ['Here’s what I found for {criteria}:', 'Good choice! These match {criteria}:', 'I found these for {criteria}:'],
            'tl' => ['Ito ang nahanap ko para sa {criteria}:', 'Heto ang mga pasok sa {criteria}:'],
            'tg' => ['Ito ang mga nahanap ko for {criteria}:', 'Heto ang options for {criteria}:'],
        ],
        'search_refined' => [
            'en' => ['Got it{change}! Narrowing it down to {criteria}:', 'Great{change}! Here’s {criteria}:', 'Sure{change}! Updated results for {criteria}:'],
            'tl' => ['Sige{change}! Pinaliit ko sa {criteria}:', 'Ayos{change}! Ito na ang para sa {criteria}:'],
            'tg' => ['Got it{change}! Here’s the updated list for {criteria}:', 'Sige{change}! Ito na ang results for {criteria}:'],
        ],
        'search_saved' => [
            'en' => ['Based on your saved preferences ({saved}), here are my picks:'],
            'tl' => ['Batay sa mga preference mo ({saved}), ito ang mga mairerekomenda ko:'],
            'tg' => ['Based sa saved preferences mo ({saved}), ito ang picks ko:'],
        ],
        'no_results' => [
            'en' => ['I couldn’t find any listed restaurant with {criteria}. Try a higher budget, another municipality or a different food.'],
            'tl' => ['Wala akong nahanap na kainan na may {criteria}. Subukan mong taasan ang budget, ibang bayan, o ibang pagkain.'],
            'tg' => ['Wala akong nahanap na resto with {criteria}. Try mo ng mas mataas na budget, ibang town, o ibang food.'],
        ],
        'relaxed_budget' => [
            'en' => ['Nothing fits {budget} right now, so here are the closest options {criteria} if you can spend a bit more:'],
            'tl' => ['Walang pasok sa {budget} ngayon, kaya ito ang pinakamalapit na options {criteria} kung kaya ng kaunting dagdag:'],
            'tg' => ['Walang pasok sa {budget} ngayon, so ito ang closest options {criteria} kung okay ang konting dagdag:'],
        ],
        'relaxed_municipality' => [
            'en' => ['I couldn’t find a match in {town}, so here are the closest ones {criteria} elsewhere in the district:'],
            'tl' => ['Wala akong nahanap sa {town}, kaya ito ang pinakamalapit {criteria} sa ibang bayan sa distrito:'],
            'tg' => ['Walang match sa {town}, so ito ang closest {criteria} sa ibang town sa district:'],
        ],
        'cheap_note' => [
            'en' => [' (I took “affordable” to mean ₱{limit} or less per dish.)'],
            'tl' => [' (Itinuring kong “mura” ang ₱{limit} pababa bawat ulam.)'],
            'tg' => [' (I took “affordable” as ₱{limit} or less per dish.)'],
        ],
        'outside_area' => [
            'en' => ['DineAI only covers the 2nd District of Oriental Mindoro (Bansud, Bongabong, Bulalacao, Gloria, Mansalay, Pinamalayan and Roxas), so I don’t have restaurants in {area}. Want me to search one of those towns instead?'],
            'tl' => ['Ang DineAI ay para lang sa ikalawang distrito ng Oriental Mindoro (Bansud, Bongabong, Bulalacao, Gloria, Mansalay, Pinamalayan at Roxas), kaya wala akong kainan sa {area}. Gusto mo bang maghanap sa isa sa mga bayang iyon?'],
            'tg' => ['DineAI only covers the 2nd District ng Oriental Mindoro (Bansud, Bongabong, Bulalacao, Gloria, Mansalay, Pinamalayan at Roxas), so wala akong resto sa {area}. Gusto mo bang mag-search sa isa sa mga town na ’yan?'],
        ],
        'unsupported_diet' => [
            'en' => [' Note: restaurants don’t tag dishes as {diet} on DineAI yet, so please check with the restaurant.'],
            'tl' => [' Paalala: wala pang tag na {diet} ang mga ulam sa DineAI, kaya mas mabuting itanong sa kainan.'],
            'tg' => [' Note: wala pang {diet} tag ang dishes sa DineAI, so better to ask the restaurant.'],
        ],
        'fallback' => [
            'en' => ['I’m a food assistant, so that’s outside what I can help with. I can find restaurants, dishes, prices and opening hours in the 2nd District of Oriental Mindoro. What would you like to eat?',
                'Sorry, I can only help with food and restaurants. Want me to recommend something to eat?'],
            'tl' => ['Pasensya na, pagkain at kainan lang ang kaya kong sagutin. Gusto mo bang hanapan kita ng makakain?'],
            'tg' => ['Sorry, food and restaurants lang ang kaya kong i-answer. Gusto mo bang mag-recommend ako ng food?'],
        ],
        'unknown' => [
            'en' => ['Sorry, I didn’t quite get that. You can tell me a food (like “chicken”), a budget (“under ₱150”) or a town (“in Gloria”).'],
            'tl' => ['Pasensya, hindi ko masyadong naintindihan. Pwede mong sabihin ang pagkain (“manok”), budget (“hanggang ₱150”) o bayan (“sa Gloria”).'],
            'tg' => ['Sorry, di ko masyadong na-gets. Pwede mong sabihin ang food (“chicken”), budget (“below ₱150”) o town (“sa Gloria”).'],
        ],
        'clarify_state' => [
            'en' => ['Sorry for the confusion! I’m currently searching for {criteria}. You can change any part — say a town (“in Roxas”), a budget (“under ₱200”) or a food (“seafood”).'],
            'tl' => ['Pasensya sa kalituhan! Ang hinahanap ko ngayon ay {criteria}. Pwede mong baguhin — sabihin ang bayan (“sa Roxas”), budget (“hanggang ₱200”) o pagkain (“seafood”).'],
            'tg' => ['Sorry sa confusion! Ang sine-search ko ngayon ay {criteria}. Pwede mong palitan — town (“sa Roxas”), budget (“below ₱200”) o food (“seafood”).'],
        ],
        'clarify_generic' => [
            'en' => ['Let me put it simply: tell me what you want to eat, how much you want to spend, or which town you’re in, and I’ll suggest restaurants from DineAI’s listings.'],
            'tl' => ['Sa madaling salita: sabihin mo kung ano ang gusto mong kainin, magkano ang budget, o saang bayan ka, at magrerekomenda ako ng kainan.'],
            'tg' => ['Simply put: sabihin mo lang kung anong food, magkano ang budget, o saang town ka, and I’ll suggest restaurants.'],
        ],
        'need_restaurant' => [
            'en' => ['Which restaurant do you mean? Tell me its name, or ask me for recommendations first.'],
            'tl' => ['Aling kainan ang tinutukoy mo? Sabihin mo ang pangalan, o magpa-rekomenda ka muna.'],
            'tg' => ['Aling resto ang tinutukoy mo? Sabihin mo ang name, or ask me for recommendations first.'],
        ],
        'more_none' => [
            'en' => ['That’s everything I have for {criteria}. Try another town, a different food or a higher budget for more options.'],
            'tl' => ['Iyan na lahat ng mayroon ako para sa {criteria}. Subukan ang ibang bayan, ibang pagkain o mas mataas na budget.'],
            'tg' => ['’Yan na lahat ng meron ako for {criteria}. Try ibang town, ibang food o mas mataas na budget.'],
        ],
        'more_intro' => [
            'en' => ['Here are more options for {criteria}:'],
            'tl' => ['Heto pa ang ibang options para sa {criteria}:'],
            'tg' => ['Ito pa ang ibang options for {criteria}:'],
        ],
    ];

    private const GENERAL = [
        'identity' => [
            'en' => 'I’m DineAI, a food assistant for the 2nd District of Oriental Mindoro. I understand English, Filipino and Taglish, and I recommend restaurants and dishes from DineAI’s verified listings based on your taste, budget and location.',
            'tl' => 'Ako si DineAI, isang food assistant para sa ikalawang distrito ng Oriental Mindoro. Nakakaintindi ako ng English, Filipino at Taglish, at nagrerekomenda ako ng kainan at ulam mula sa mga listing ng DineAI.',
            'tg' => 'Ako si DineAI, food assistant for the 2nd District ng Oriental Mindoro. Gets ko ang English, Filipino at Taglish, and I recommend restaurants and dishes from DineAI’s listings.',
        ],
        'how' => [
            'en' => 'I match restaurants to what you ask for — food category, budget, town and dietary needs — and rank them using your saved preferences, ratings from customers and how popular they are. Prices, menus and hours come straight from each restaurant’s DineAI listing.',
            'tl' => 'Itinutugma ko ang mga kainan sa hinihingi mo — pagkain, budget, bayan at dietary needs — at inaayos ayon sa preferences mo, rating ng mga customer at kasikatan. Ang presyo, menu at oras ay galing mismo sa listing ng bawat kainan.',
            'tg' => 'Mina-match ko ang restaurants sa request mo — food, budget, town at dietary needs — tapos ranked by preferences mo, ratings at popularity. Ang prices, menu at hours ay galing sa listing mismo ng resto.',
        ],
        'free' => [
            'en' => 'Yes, the assistant is free to use for DineAI customers.',
            'tl' => 'Oo, libre gamitin ang assistant para sa mga customer ng DineAI.',
            'tg' => 'Yes, libre ang assistant for DineAI customers.',
        ],
        'help' => [
            'en' => "Here’s what you can ask me:\n• “Chicken meals under ₱150 in Gloria”\n• “Something spicy near me”\n• “What’s on the menu at <restaurant>?”\n• “Is <restaurant> open now?”\n• “Which one has the highest rating?”\n• “What is kinilaw?”",
            'tl' => "Ito ang mga pwede mong itanong:\n• “Manok na hanggang ₱150 sa Gloria”\n• “May maanghang ba malapit dito?”\n• “Ano ang menu ng <kainan>?”\n• “Bukas pa ba ang <kainan>?”\n• “Alin ang may pinakamataas na rating?”\n• “Ano ang kinilaw?”",
            'tg' => "Pwede mo akong tanungin ng:\n• “Chicken meals below ₱150 sa Gloria”\n• “Any spicy food near me?”\n• “Ano ang menu ng <restaurant>?”\n• “Open pa ba ang <restaurant>?”\n• “Alin ang highest rating?”\n• “Ano ang kinilaw?”",
        ],
        'smalltalk' => [
            'en' => 'Got it! Whenever you’re ready, tell me what you’d like to eat.',
            'tl' => 'Sige! Sabihin mo lang kapag handa ka na kung ano ang gusto mong kainin.',
            'tg' => 'Okay! Sabihin mo lang kung ready ka na, anong food ang gusto mo.',
        ],
    ];

    public function __construct(private string $lang = 'en', private string $seed = '') {}

    public static function forLanguage(string $language, string $seed = ''): self
    {
        return new self(match ($language) {
            'Tagalog' => 'tl',
            'Taglish' => 'tg',
            default => 'en',
        }, $seed);
    }

    public function lang(): string
    {
        return $this->lang;
    }

    /**
     * @param  array<string, string|int|float>  $params
     */
    public function say(string $key, array $params = []): string
    {
        $variants = self::PHRASES[$key][$this->lang] ?? self::PHRASES[$key]['en'];
        $text = $variants[crc32($key.'|'.$this->seed) % count($variants)];

        return strtr($text, collect($params)->mapWithKeys(fn ($value, $name) => ['{'.$name.'}' => (string) $value])->all());
    }

    public function general(string $topic): string
    {
        return self::GENERAL[$topic][$this->lang] ?? self::GENERAL[$topic]['en'];
    }

    /**
     * "chicken dishes up to ₱150 in Gloria", in the reply language.
     *
     * @param  array<string, mixed>  $filters  ConversationContext filters
     */
    public function criteria(array $filters, bool $withBudget = true, bool $withTown = true): string
    {
        $parts = [];
        $food = array_values($filters['category_names'] ?? []);
        $keywords = $filters['keywords'] ?? [];
        $cuisines = array_map('ucfirst', $filters['cuisines'] ?? []);
        $what = array_values(array_unique([...$cuisines, ...$food, ...array_map(fn ($word) => "“{$word}”", $keywords)]));
        $attributes = array_map(fn ($value) => self::attributeLabel($value, $this->lang), $filters['food_attributes'] ?? []);

        $noun = match ($this->lang) {
            'tl' => 'pagkain',
            default => 'dishes',
        };
        $parts[] = $what === [] ? ($attributes === [] ? match ($this->lang) {
            'tl' => 'mga kainan',
            'tg' => 'restaurants',
            default => 'restaurants',
        } : self::join($attributes, $this->lang).' '.$noun) : self::join([...$attributes, ...$what], $this->lang).($attributes === [] && $food !== [] ? ' '.$noun : '');

        if ($withBudget && isset($filters['budget_label'])) {
            $parts[] = match ($this->lang) {
                'tl' => str_replace('up to', 'hanggang', $filters['budget_label']),
                default => $filters['budget_label'],
            };
        }
        if ($withTown && isset($filters['municipality'])) {
            $town = ucfirst($filters['municipality']);
            $parts[] = $this->lang === 'en' ? "in {$town}" : "sa {$town}";
        } elseif ($withTown && ($filters['near_me'] ?? false)) {
            $parts[] = match ($this->lang) {
                'tl' => 'malapit sa iyo',
                'tg' => 'near you',
                default => 'near you',
            };
        }
        if ($filters['open_now'] ?? false) {
            $parts[] = match ($this->lang) {
                'tl' => 'na bukas ngayon',
                default => 'open now',
            };
        }

        return implode(' ', array_filter($parts));
    }

    /**
     * @param  list<string>  $items
     */
    public static function join(array $items, string $lang = 'en'): string
    {
        $items = array_values($items);
        $and = $lang === 'en' ? 'and' : 'at';

        return match (count($items)) {
            0 => '',
            1 => $items[0],
            2 => "{$items[0]} {$and} {$items[1]}",
            default => implode(', ', array_slice($items, 0, -1)).", {$and} ".end($items),
        };
    }

    public static function attributeLabel(string $value, string $lang = 'en'): string
    {
        return match ($value) {
            'spicy' => $lang === 'tl' ? 'maanghang' : 'spicy',
            'vegetarian' => 'vegetarian',
            'no_pork' => $lang === 'tl' ? 'walang baboy' : 'pork-free',
            'for_sharing' => $lang === 'tl' ? 'pang-share' : 'sharing',
            'kid_friendly' => 'kid-friendly',
            'low_sugar' => $lang === 'tl' ? 'mababa sa asukal' : 'low-sugar',
            'low_sodium' => $lang === 'tl' ? 'mababa sa asin' : 'low-sodium',
            'not_spicy' => $lang === 'tl' ? 'hindi maanghang' : 'not spicy',
            'allergy' => $lang === 'tl' ? 'allergen-free' : 'allergen-free',
            default => str_replace('_', ' ', $value),
        };
    }

    public static function price(float|string $price): string
    {
        $value = (float) $price;

        return '₱'.(floor($value) == $value ? number_format($value) : number_format($value, 2));
    }

    /**
     * "₱50–₱120", or just "₱50" when every price is the same.
     */
    public static function priceSpan(float|string $min, float|string $max): string
    {
        return (float) $min === (float) $max ? self::price($min) : self::price($min).'–'.self::price($max);
    }

    /**
     * Language guess for the rule-based fallback (the AI service normally decides).
     */
    public static function detectLanguage(string $text): string
    {
        $words = preg_split('/[^\p{L}\']+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
        $tagalog = ['ang', 'ng', 'mga', 'sa', 'ba', 'po', 'ko', 'ako', 'mo', 'ka', 'naman', 'lang', 'yung', 'na', 'kayo', 'saan', 'ano', 'may', 'meron', 'wala', 'gusto', 'masarap', 'mura', 'pwede', 'magkano', 'alin', 'hindi', 'salamat', 'kainan', 'pagkain', 'kain', 'kumain', 'nila', 'sila', 'yun', 'dito', 'doon', 'paano', 'bakit', 'ngayon', 'sana', 'kasi', 'para', 'din', 'rin', 'pa', 'nga'];
        $english = ['the', 'a', 'an', 'is', 'are', 'i', 'you', 'what', 'where', 'which', 'how', 'can', 'do', 'does', 'for', 'with', 'in', 'of', 'to', 'my', 'me', 'please', 'any', 'want', 'find', 'show', 'recommend', 'restaurant', 'restaurants', 'food', 'near', 'cheap', 'affordable', 'below', 'under', 'meal', 'meals', 'best', 'open', 'menu', 'price', 'rating'];
        $tl = count(array_intersect($words, $tagalog));
        $en = count(array_intersect($words, $english));

        return match (true) {
            $tl >= 2 && $en >= 2 => 'Taglish',
            $tl > $en => 'Tagalog',
            default => 'English',
        };
    }
}
