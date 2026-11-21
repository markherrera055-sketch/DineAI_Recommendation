<?php

namespace App\Services\Recommendations\Behavior;

use App\Enums\Municipality;
use App\Models\FoodCategory;
use App\Models\MenuItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What a customer's search text is about, so the search can teach DineAI something without
 * keeping or re-reading the text later:
 *
 *  - municipality: a 2nd District municipality named as a whole word ("lomi gloria");
 *  - food category: a category whose name appears in the text ("grilled chicken" → Chicken),
 *    or a significant word of the text inside a category name ("noodles" → Noodles and
 *    Pasta); otherwise the most common category of available dishes whose name contains
 *    the text ("sinigang" → that dish's category).
 *
 * No match leaves the field null; an unresolved search adds nothing to the profile.
 */
class SearchResolver
{
    private const MIN_WORD = 4;

    private const MIN_DISH_TEXT = 3;

    /** @var Collection<int, FoodCategory>|null */
    private ?Collection $categories = null;

    /**
     * @return array{food_category_id: int|null, municipality: Municipality|null}
     */
    public function resolve(string $text): array
    {
        $text = Str::lower(Str::squish($text));
        $municipality = $this->municipality($text);

        if ($municipality !== null) {
            $text = Str::squish(preg_replace('/\b'.preg_quote($municipality->value, '/').'\b/u', ' ', $text) ?? $text);
        }

        return [
            'food_category_id' => $text === '' ? null : $this->category($text),
            'municipality' => $municipality,
        ];
    }

    private function municipality(string $text): ?Municipality
    {
        foreach (Municipality::secondDistrict() as $place) {
            if (preg_match('/\b'.preg_quote($place->value, '/').'\b/u', $text) === 1) {
                return $place;
            }
        }

        return null;
    }

    private function category(string $text): ?int
    {
        $categories = $this->categories ??= FoodCategory::query()->orderBy('id')->get(['id', 'name', 'slug']);

        $named = $categories
            ->filter(fn (FoodCategory $category) => preg_match('/\b'.preg_quote(Str::lower($category->name), '/').'\b/u', $text) === 1)
            ->sortByDesc(fn (FoodCategory $category) => mb_strlen($category->name))
            ->first();

        if ($named !== null) {
            return $named->id;
        }

        $words = array_filter(preg_split('/[^\p{L}\p{N}]+/u', $text) ?: [], fn (string $word) => mb_strlen($word) >= self::MIN_WORD);
        foreach ($categories as $category) {
            $nameWords = preg_split('/[^\p{L}\p{N}]+/u', Str::lower($category->name)) ?: [];
            if (array_intersect($words, $nameWords) !== []) {
                return $category->id;
            }
        }

        if (mb_strlen($text) < self::MIN_DISH_TEXT) {
            return null;
        }

        $like = '%'.addcslashes($text, '%_\\').'%';

        $categoryId = MenuItem::query()
            ->available()
            ->whereNotNull('food_category_id')
            ->where('name', 'like', $like)
            ->toBase()
            ->selectRaw('food_category_id, count(*) as dishes')
            ->groupBy('food_category_id')
            ->orderByDesc('dishes')
            ->orderBy('food_category_id')
            ->value('food_category_id');

        return $categoryId === null ? null : (int) $categoryId;
    }
}
