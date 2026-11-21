<?php

namespace App\Http\Controllers;

use App\Enums\InteractionSource;
use App\Enums\InteractionType;
use App\Models\MenuItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Live customer engagement for the signed-in owner's restaurant, counted from
 * customer interactions, favorites and reviews.
 *
 * The existing /owner/dashboard and /owner/insights screens still return sample data;
 * this endpoint is the real data source they can move to.
 */
class OwnerAnalyticsController extends Controller
{
    private const PERIODS = [7, 30, 90];

    private const TOP_MENU_ITEMS_LIMIT = 5;

    public function engagement(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'days' => ['nullable', 'integer', Rule::in(self::PERIODS)],
        ]);

        $restaurant = $request->user()->restaurant;

        abort_if($restaurant === null, Response::HTTP_CONFLICT, OwnerRestaurantController::NO_RESTAURANT);

        $days = (int) ($filters['days'] ?? 30);
        $from = now()->subDays($days - 1)->startOfDay();
        $inPeriod = fn () => $restaurant->interactions()->whereIn('type', InteractionType::dashboard())->where('created_at', '>=', $from)->toBase();

        $totals = $inPeriod()->selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type');

        $daily = $inPeriod()
            ->selectRaw('DATE(created_at) as day, type, count(*) as total')
            ->groupByRaw('DATE(created_at), type')
            ->get()
            ->groupBy('day');

        $sources = $inPeriod()
            ->whereNotNull('source')
            ->selectRaw('source, count(*) as total')
            ->groupBy('source')
            ->pluck('total', 'source');

        $menuClicks = fn (Builder $query) => $query
            ->where('type', InteractionType::MenuItemClick)
            ->where('created_at', '>=', $from);

        $topMenuItems = $restaurant->menuItems()
            ->whereHas('interactions', $menuClicks)
            ->withCount(['interactions as clicks' => $menuClicks])
            ->orderByDesc('clicks')
            ->orderBy('id')
            ->limit(self::TOP_MENU_ITEMS_LIMIT)
            ->get();

        return response()->json([
            'data' => [
                'period' => [
                    'days' => $days,
                    'from' => $from->toDateString(),
                    'to' => now()->toDateString(),
                ],
                'totals' => [
                    ...self::countsByType($totals->all()),
                    'favorites' => $restaurant->favoritedBy()->count(),
                    'new_favorites' => $restaurant->favoritedBy()->wherePivot('created_at', '>=', $from)->count(),
                ],
                'rating' => $restaurant->ratingSummary(),
                'daily' => collect(range(0, $days - 1))->map(function (int $offset) use ($from, $daily) {
                    $day = $from->copy()->addDays($offset)->toDateString();

                    return [
                        'date' => $day,
                        ...self::countsByType($daily->get($day, collect())->pluck('total', 'type')->all()),
                    ];
                }),
                'sources' => collect(InteractionSource::cases())->map(fn (InteractionSource $source) => [
                    'source' => $source->value,
                    'label' => $source->label(),
                    'total' => (int) ($sources[$source->value] ?? 0),
                ]),
                'top_menu_items' => $topMenuItems->map(fn (MenuItem $item) => [
                    'id' => $item->id,
                    'name' => $item->name,
                    'clicks' => $item->clicks,
                ]),
            ],
        ]);
    }

    /**
     * Zero-filled counts keyed by the plural type, e.g. `restaurant_views`.
     *
     * @param  array<string, int|string>  $totals  count per InteractionType value
     * @return array<string, int>
     */
    private static function countsByType(array $totals): array
    {
        return collect(InteractionType::engagement())
            ->mapWithKeys(fn (InteractionType $type) => [$type->value.'s' => (int) ($totals[$type->value] ?? 0)])
            ->all();
    }
}
