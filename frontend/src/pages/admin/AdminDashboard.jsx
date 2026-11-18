import { useCallback, useMemo } from 'react';
import { useSearchParams } from 'react-router';
import DashboardActivity from '../../components/admin/DashboardActivity';
import BudgetDistributionChart from '../../components/analytics/BudgetDistributionChart';
import { formatRange } from '../../components/analytics/chartTheme';
import CustomerEngagementChart from '../../components/analytics/CustomerEngagementChart';
import CustomerRegistrationChart from '../../components/analytics/CustomerRegistrationChart';
import DashboardFilters from '../../components/analytics/DashboardFilters';
import DashboardSummaryCards from '../../components/analytics/DashboardSummaryCards';
import FoodPreferenceChart from '../../components/analytics/FoodPreferenceChart';
import PopularRecommendationsChart from '../../components/analytics/PopularRecommendationsChart';
import RatingsAnalyticsChart from '../../components/analytics/RatingsAnalyticsChart';
import RestaurantAnalyticsChart from '../../components/analytics/RestaurantAnalyticsChart';
import TopRestaurantsTable from '../../components/analytics/TopRestaurantsTable';
import { PageHeader } from '../../components/ui/PageStates';
import { daysBetween, readFilters, toApiParams } from '../../lib/analyticsFilters';

/**
 * The System Admin Dashboard: system-wide analytics plus what needs attention.
 *
 * Filters live in the URL; every section fetches its own Laravel endpoint with them,
 * so changing a filter refreshes the charts in place.
 */
export default function AdminDashboard() {
  const [searchParams, setSearchParams] = useSearchParams();
  const queryString = searchParams.toString();
  const filters = useMemo(() => readFilters(new URLSearchParams(queryString)), [queryString]);
  const params = useMemo(() => toApiParams(filters), [filters]);
  const scope = formatRange(filters.from, filters.to);
  const days = daysBetween(filters.from, filters.to);

  const updateFilters = useCallback(
    (patch) =>
      setSearchParams(
        (current) => {
          const next = new URLSearchParams(current);
          Object.entries(patch).forEach(([key, value]) => (value == null || value === '' ? next.delete(key) : next.set(key, value)));
          if (next.get('range') !== 'custom') {
            next.delete('from');
            next.delete('to');
          }
          return next;
        },
        { replace: true },
      ),
    [setSearchParams],
  );
  const resetFilters = useCallback(() => setSearchParams({}, { replace: true }), [setSearchParams]);

  return (
    <>
      <PageHeader title="System Admin Dashboard" subtitle="Customer preferences, restaurant performance and recommendation activity from the DineAI database." />

      {/* Sticks just below the fixed header on large screens; on phones the wrapped filter row would cover too much. */}
      <div className="z-20 -mx-1 mt-6 bg-canvas/90 px-1 py-2 backdrop-blur supports-backdrop-filter:bg-canvas/75 lg:sticky lg:top-[76px]">
        <DashboardFilters filters={filters} onChange={updateFilters} onReset={resetFilters} isFiltered={queryString !== ''} />
      </div>

      <div className="mt-4 space-y-6">
        <DashboardSummaryCards params={params} days={days} />

        <div className="grid gap-6 xl:grid-cols-12">
          <CustomerRegistrationChart params={params} scope={scope} className="xl:col-span-7" />
          <RestaurantAnalyticsChart params={params} className="xl:col-span-5" />
        </div>

        <CustomerEngagementChart params={params} scope={scope} />

        <div className="grid gap-6 xl:grid-cols-2">
          <FoodPreferenceChart params={params} />
          <BudgetDistributionChart params={params} />
        </div>

        <div className="grid gap-6 xl:grid-cols-2">
          <PopularRecommendationsChart params={params} scope={scope} />
          <RatingsAnalyticsChart params={params} scope={scope} />
        </div>

        <TopRestaurantsTable params={params} scope={scope} />

        <DashboardActivity />
      </div>
    </>
  );
}
