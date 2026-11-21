<?php

namespace App\Http\Controllers;

use App\Enums\BudgetRange;
use App\Enums\InteractionSource;
use App\Enums\Municipality;
use App\Http\Requests\BrowseRestaurantsRequest;
use App\Http\Resources\RestaurantSummaryResource;
use App\Models\Restaurant;
use App\Services\InteractionRecorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Browse and search listed restaurants in the 2nd District.
 *
 * The budget filter keeps restaurants with at least one available dish priced inside the
 * chosen range, the same rule as the Explore Map. "Open now" uses the restaurant's
 * opening hours in Philippine time; restaurants without hours are left out of it.
 */
class RestaurantBrowseController extends Controller
{
    private const PER_PAGE = 12;

    public function index(BrowseRestaurantsRequest $request, InteractionRecorder $recorder): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $customer = $request->user();
        $search = trim((string) ($filters['search'] ?? ''));
        $budget = isset($filters['budget']) ? BudgetRange::from($filters['budget']) : null;
        $available = fn (Builder $items) => $items->available();

        $query = Restaurant::query()
            ->listed()
            ->inSecondDistrict()
            ->when($search !== '', fn (Builder $query) => $query->search($search))
            ->when($filters['municipality'] ?? null, fn (Builder $query, string $municipality) => $query->where('municipality', $municipality))
            ->when($filters['category'] ?? null, fn (Builder $query, string $slug) => $query->inCategory($slug))
            ->when($budget, fn (Builder $query, BudgetRange $budget) => $query->withinBudget($budget))
            ->with(['categories' => fn ($query) => $query->orderBy('food_categories.id')])
            ->withMin(['menuItems as min_price' => $available], 'price')
            ->withMax(['menuItems as max_price' => $available], 'price')
            ->withCount('visibleReviews as reviews_count')
            ->withAvg('visibleReviews as rating_average', 'rating')
            ->withExists(['favoritedBy as is_favorite' => fn (Builder $users) => $users->whereKey($customer->id)]);

        match ($filters['sort'] ?? 'rating') {
            'name' => $query->orderBy('restaurants.name'),
            'newest' => $query->latest('restaurants.created_at')->latest('restaurants.id'),
            'price_low' => $query->orderByRaw('min_price is null')->orderBy('min_price')->orderBy('restaurants.name'),
            default => $query->orderByRaw('rating_average is null')->orderByDesc('rating_average')->orderByDesc('reviews_count')->orderBy('restaurants.name'),
        };

        if ($request->boolean('open_now')) {
            // Opening hours are JSON, so "open now" is decided in PHP over the filtered set.
            $restaurants = $query->get()->filter(fn (Restaurant $restaurant) => $restaurant->isOpenNow() === true)->values();
            $page = (int) ($filters['page'] ?? 1);
            $paginator = new LengthAwarePaginator(
                $restaurants->forPage($page, self::PER_PAGE)->values(),
                $restaurants->count(),
                self::PER_PAGE,
                $page,
                ['path' => $request->url(), 'query' => $request->query()],
            );
        } else {
            $paginator = $query->paginate(self::PER_PAGE)->withQueryString();
        }

        if ($paginator->currentPage() === 1) {
            if ($search !== '') {
                $recorder->search($customer, $search, InteractionSource::Browse);
            }
            if (isset($filters['municipality'])) {
                $recorder->locationSearch($customer, Municipality::from($filters['municipality']), InteractionSource::Browse);
            }
        }

        return RestaurantSummaryResource::collection($paginator);
    }
}
