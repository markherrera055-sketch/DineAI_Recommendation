<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\AnalyticsBatchRequest;
use App\Http\Requests\AnalyticsRequest;
use App\Services\Analytics\DashboardAnalytics;
use App\Services\Analytics\PlatformAnalytics;
use App\Support\CsvExport;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The administrator's analytics dashboard. One endpoint per dashboard section so each
 * chart loads (and fails) on its own; all of them accept the same filters
 * (from, to, interval, municipality, category). See DashboardAnalytics.
 *
 * `batch` returns several sections in one response (one request instead of eight when
 * the dashboard opens or a filter changes); a section that fails is reported under
 * `errors` without failing the others.
 */
class AnalyticsController extends Controller
{
    public function __construct(private PlatformAnalytics $platform) {}

    public function summary(AnalyticsRequest $request): JsonResponse
    {
        return $this->respond($request, 'summary');
    }

    public function registrations(AnalyticsRequest $request): JsonResponse
    {
        return $this->respond($request, 'registrations');
    }

    public function restaurants(AnalyticsRequest $request): JsonResponse
    {
        return $this->respond($request, 'restaurants');
    }

    public function foodPreferences(AnalyticsRequest $request): JsonResponse
    {
        return $this->respond($request, 'food-preferences');
    }

    public function recommendations(AnalyticsRequest $request): JsonResponse
    {
        return $this->respond($request, 'recommendations');
    }

    public function engagement(AnalyticsRequest $request): JsonResponse
    {
        return $this->respond($request, 'engagement');
    }

    public function budgets(AnalyticsRequest $request): JsonResponse
    {
        return $this->respond($request, 'budgets');
    }

    public function ratings(AnalyticsRequest $request): JsonResponse
    {
        return $this->respond($request, 'ratings');
    }

    public function batch(AnalyticsBatchRequest $request): JsonResponse
    {
        $filters = $request->filters();
        // One instance for every section, so shared lookups are only queried once.
        $analytics = new DashboardAnalytics($filters);
        $data = [];
        $errors = [];

        foreach ($request->sections() as $section) {
            try {
                $data[$section] = $this->section($analytics, $section);
            } catch (Throwable $exception) {
                report($exception);
                $errors[$section] = 'This section couldn’t be loaded. Please try again.';
            }
        }

        return response()->json([
            'data' => (object) $data,
            'errors' => (object) $errors,
            'filters' => $filters->toArray(),
        ]);
    }

    public function topRestaurants(AnalyticsRequest $request): JsonResponse
    {
        $filters = $request->filters();
        $ranking = (new DashboardAnalytics($filters))->topRestaurants(
            sort: $request->input('sort', 'engagement'),
            direction: $request->input('direction', $request->input('sort') === 'name' ? 'asc' : 'desc'),
            page: (int) $request->input('page', 1),
            perPage: (int) $request->input('per_page', 10),
        );

        return response()->json([...$ranking, 'filters' => $filters->toArray()]);
    }

    /**
     * The dashboard as a CSV report for the same filters: the headline totals, then every
     * restaurant's ranking (engagement, rating, reviews, favorites, recommendations).
     */
    public function export(AnalyticsRequest $request): StreamedResponse
    {
        $filters = $request->filters();
        $analytics = new DashboardAnalytics($filters);
        $summary = $analytics->summary();
        $ranking = $analytics->topRestaurants(
            sort: $request->input('sort', 'engagement'),
            direction: $request->input('direction', $request->input('sort') === 'name' ? 'asc' : 'desc'),
            page: 1,
            perPage: PHP_INT_MAX,
        );
        $period = $filters->from->toDateString().' to '.$filters->to->toDateString();
        $labels = [
            'customers' => 'Customers',
            'restaurants' => 'Restaurants',
            'menu_items' => 'Menu items',
            'recommendations' => 'Recommendations',
            'reviews' => 'Reviews',
            'interactions' => 'Customer interactions',
        ];

        return CsvExport::download(CsvExport::filename('analytics-report'), ['DineAI analytics report', $period], function (callable $write) use ($filters, $summary, $ranking, $labels): void {
            $write(['Municipality', $filters->municipality?->label() ?? 'All']);
            $write(['Food category', $filters->category?->name ?? 'All']);
            $write([]);
            $write(['Metric', 'Total', 'Added in period', 'Previous period', 'Change (%)']);

            foreach ($labels as $key => $label) {
                $row = $summary[$key];
                $write([$label, $row['total'], $row['current'], $row['previous'], $row['change']]);
            }

            $write(['Average rating', $summary['reviews']['average_rating'] ?? null]);
            $write([]);
            $write(['Rank', 'Restaurant', 'Municipality', 'Listed', 'Engagement', 'Rating', 'Reviews', 'Favorites', 'Recommendations']);

            foreach ($ranking['data'] as $row) {
                $write([$row['rank'], $row['name'], $row['municipality_label'], $row['is_listed'], $row['engagement'], $row['rating'], $row['reviews'], $row['favorites'], $row['recommendations']]);
            }
        });
    }

    private function respond(AnalyticsRequest $request, string $section): JsonResponse
    {
        $filters = $request->filters();

        return response()->json([
            'data' => $this->section(new DashboardAnalytics($filters), $section),
            'filters' => $filters->toArray(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function section(DashboardAnalytics $analytics, string $section): array
    {
        return match ($section) {
            'summary' => $analytics->summary(),
            'registrations' => $analytics->registrations(),
            'restaurants' => $analytics->restaurantDistribution(),
            'food-preferences' => $analytics->foodPreferences($this->platform),
            'recommendations' => $analytics->recommendations(),
            'engagement' => $analytics->engagement(),
            'budgets' => $analytics->budgets($this->platform),
            'ratings' => $analytics->ratings(),
        };
    }
}
