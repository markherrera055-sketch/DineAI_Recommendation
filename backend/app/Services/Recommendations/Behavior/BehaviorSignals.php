<?php

namespace App\Services\Recommendations\Behavior;

use App\Enums\BehaviorDimension;
use App\Enums\InteractionSource;
use App\Enums\InteractionType;
use App\Models\CustomerInteraction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Turns one stored interaction into changes to the learned profile ("implicit feedback").
 *
 * 1. Signal weight (config `dineai.behavior.weights`):
 *
 *  | Event                                               | Signal                    | Default |
 *  |-----------------------------------------------------|---------------------------|---------|
 *  | search (resolved to a category and/or municipality) | search                    | +1      |
 *  | menu_item_click from Discover or the chatbot        | recommendation_dish_click | +3      |
 *  | menu_item_click anywhere else                       | menu_item_view            | +2      |
 *  | recommendation_click                                | recommendation_click      | +3      |
 *  | restaurant_view                                     | restaurant_view           | +2      |
 *  | restaurant_menu_view                                | restaurant_menu_view      | +1      |
 *  | restaurant_link_click (call, email, open in map)    | restaurant_link_click     | +3      |
 *  | favorite_added / favorite_removed                   | favorite_added / _removed | +5 / −5 |
 *  | review_posted                                       | by the review's stars     | −2 … +4 |
 *  | location_search / location_browse                   | location_*                | +1      |
 *  | map_interaction (pin selected)                      | map_interaction           | +1      |
 *
 * 2. Where it goes, for weight w:
 *  - a dish event: the dish +w, its food category +w, its restaurant +w × spread.restaurant;
 *  - a restaurant event: the restaurant +w, and w shared among the food categories of its
 *    available dishes in proportion to how many dishes each has (a menu of 6 bilao and 2
 *    silog dishes gives bilao 6/8 of w), because that is what the customer looked at.
 *    Restaurants tag many categories they barely serve, so the tags are only used, w split
 *    equally, when the restaurant has no categorised available dish. Either way the shares
 *    add up to w, so a long menu or many tags doesn't multiply interest;
 *  - any restaurant or dish event: its municipality +w × spread.municipality;
 *  - a search: the resolved category +w and/or municipality +w; unresolved searches teach
 *    nothing. Only the first `search_daily_cap` searches per subject per day count;
 *  - location events: the municipality +w (interest in an area, never treated as where
 *    the customer is).
 *
 * Recommendations that were shown but not opened add nothing: ignoring is not dislike.
 */
class BehaviorSignals
{
    private const RECOMMENDATION_SOURCES = [InteractionSource::Discover, InteractionSource::Chatbot];

    public function __construct(private BehaviorSettings $settings) {}

    /**
     * @return list<array{dimension: BehaviorDimension, key: string, delta: float}>
     */
    public function contributions(CustomerInteraction $event): array
    {
        $weight = $this->weight($event);

        if ($weight == 0.0) {
            return [];
        }

        $changes = [];
        $add = function (BehaviorDimension $dimension, int|string|null $key, float $delta) use (&$changes): void {
            if ($key !== null && $key !== '' && $delta != 0.0) {
                $changes[] = ['dimension' => $dimension, 'key' => (string) $key, 'delta' => $delta];
            }
        };

        if ($event->type === InteractionType::Search) {
            if ($this->overSearchCap($event)) {
                return [];
            }
            $add(BehaviorDimension::Category, $event->food_category_id, $weight);
            $add(BehaviorDimension::Municipality, $event->municipality, $weight);

            return $changes;
        }

        if (in_array($event->type, [InteractionType::LocationSearch, InteractionType::LocationBrowse], true)) {
            $add(BehaviorDimension::Municipality, $event->municipality, $weight);

            return $changes;
        }

        if ($event->menu_item_id !== null) {
            $add(BehaviorDimension::MenuItem, $event->menu_item_id, $weight);
            $add(BehaviorDimension::Category, $event->food_category_id, $weight);
            $add(BehaviorDimension::Restaurant, $event->restaurant_id, $weight * $this->settings->restaurantSpread);
        } elseif ($event->restaurant_id !== null) {
            $add(BehaviorDimension::Restaurant, $event->restaurant_id, $weight);
            foreach ($this->restaurantCategoryShares((int) $event->restaurant_id) as $categoryId => $share) {
                $add(BehaviorDimension::Category, $categoryId, $weight * $share);
            }
        }

        $add(BehaviorDimension::Municipality, $event->municipality, $weight * $this->settings->municipalitySpread);

        return $changes;
    }

    public function weight(CustomerInteraction $event): float
    {
        return match ($event->type) {
            InteractionType::Search => $event->food_category_id === null && $event->municipality === null ? 0.0 : $this->settings->weight('search'),
            InteractionType::MenuItemClick => $this->settings->weight(in_array($event->source, self::RECOMMENDATION_SOURCES, true) ? 'recommendation_dish_click' : 'menu_item_view'),
            InteractionType::ReviewPosted => $this->reviewWeight($event),
            default => $this->settings->weight($event->type->value),
        };
    }

    private function reviewWeight(CustomerInteraction $event): float
    {
        $rating = DB::table('reviews')
            ->where('user_id', $event->user_id)
            ->where('restaurant_id', $event->restaurant_id)
            ->value('rating');

        return $rating === null ? 0.0 : $this->settings->reviewWeight((int) $rating);
    }

    /**
     * Whether the customer already made `search_daily_cap` searches for this subject
     * earlier the same day.
     */
    private function overSearchCap(CustomerInteraction $event): bool
    {
        $day = $event->created_at->copy()->startOfDay();

        $earlier = CustomerInteraction::query()
            ->where('user_id', $event->user_id)
            ->where('type', InteractionType::Search)
            ->where('created_at', '>=', $day)
            ->where(fn (Builder $query) => $query
                ->where('created_at', '<', $event->created_at)
                ->orWhere(fn (Builder $same) => $same->where('created_at', $event->created_at)->where('id', '<', $event->id)))
            ->where(fn (Builder $query) => $query
                ->when($event->food_category_id !== null, fn (Builder $subject) => $subject->orWhere('food_category_id', $event->food_category_id))
                ->when($event->municipality !== null, fn (Builder $subject) => $subject->orWhere('municipality', $event->municipality)))
            ->count();

        return $earlier >= $this->settings->searchDailyCap;
    }

    /**
     * Each food category's share of the restaurant (adds up to 1): by its available dishes,
     * or equally among its tags when it has no categorised available dish.
     *
     * @return array<int, float> category id => share
     */
    private function restaurantCategoryShares(int $restaurantId): array
    {
        $dishes = DB::table('menu_items')
            ->where('restaurant_id', $restaurantId)
            ->where('is_available', true)
            ->whereNull('deleted_at')
            ->whereNotNull('food_category_id')
            ->groupBy('food_category_id')
            ->orderBy('food_category_id')
            ->selectRaw('food_category_id, count(*) as dishes')
            ->pluck('dishes', 'food_category_id')
            ->map(fn ($count) => (int) $count);

        if ($dishes->sum() > 0) {
            $total = $dishes->sum();

            return $dishes->mapWithKeys(fn (int $count, $categoryId) => [(int) $categoryId => $count / $total])->all();
        }

        $tags = DB::table('food_category_restaurant')
            ->where('restaurant_id', $restaurantId)
            ->orderBy('food_category_id')
            ->pluck('food_category_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $tags === [] ? [] : array_fill_keys($tags, 1 / count($tags));
    }
}
