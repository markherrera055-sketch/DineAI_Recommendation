import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import RestaurantCard from '../../components/restaurant/RestaurantCard';
import Button from '../../components/ui/Button';
import Card from '../../components/ui/Card';
import EmptyState from '../../components/ui/EmptyState';
import { ResetIcon, SearchIcon } from '../../components/ui/Icons';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import Pagination from '../../components/ui/Pagination';
import { useApiData } from '../../hooks/useApiData';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { cn } from '../../lib/cn';
import { SOURCES } from '../../lib/endpoints';
import { SECOND_DISTRICT_MUNICIPALITIES } from '../../lib/municipalities';

const FILTER_KEYS = ['search', 'municipality', 'category', 'budget', 'open_now', 'sort', 'page'];
const SORTS = [
  { value: 'rating', label: 'Top rated' },
  { value: 'name', label: 'Name (A–Z)' },
  { value: 'newest', label: 'Newest on DineAI' },
  { value: 'price_low', label: 'Lowest prices' },
];

const selectClass = 'h-10 w-full rounded-lg border border-line bg-white px-3 text-sm focus:border-forest focus:outline-none';

function Select({ label, value, onChange, options, placeholder }) {
  return (
    <label className="block">
      <span className="mb-1 block text-[12px] font-semibold tracking-wide text-muted uppercase">{label}</span>
      <select value={value} onChange={(event) => onChange(event.target.value)} className={selectClass}>
        {placeholder && <option value="">{placeholder}</option>}
        {options.map((option) => (
          <option key={option.value} value={option.value}>
            {option.label}
          </option>
        ))}
      </select>
    </label>
  );
}

/** Browse and search listed restaurants. Filters live in the URL so results can be shared and revisited. */
export default function Restaurants() {
  const [params, setParams] = useSearchParams();
  const filters = Object.fromEntries(FILTER_KEYS.map((key) => [key, params.get(key) ?? '']));
  const [search, setSearch] = useState(filters.search);
  const debouncedSearch = useDebouncedValue(search.trim(), 400);

  const { data: categoryData } = useApiData('/api/food-categories');
  const { data: preferenceData } = useApiData('/api/user/preferences');
  const { data, error, isLoading } = useApiData('/api/customer/restaurants', filters);

  function update(changes) {
    const next = { ...filters, page: '', ...changes };
    setParams(Object.fromEntries(Object.entries(next).filter(([, value]) => value !== '' && value != null)), { replace: true });
  }

  // Typing updates the URL (and the results) after a short pause.
  useEffect(() => {
    if (debouncedSearch !== filters.search) update({ search: debouncedSearch });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debouncedSearch]);

  const restaurants = data?.data ?? [];
  const hasFilters = ['search', 'municipality', 'category', 'budget', 'open_now'].some((key) => filters[key]);

  return (
    <>
      <PageHeader title="Restaurants" subtitle="Every listed restaurant in Oriental Mindoro’s 2nd District." />

      <Card className="mt-7 p-4 sm:p-5">
        <label className="relative block">
          <span className="sr-only">Search restaurants and dishes</span>
          <SearchIcon size={18} className="pointer-events-none absolute top-1/2 left-3.5 -translate-y-1/2 text-muted" />
          <input
            type="search"
            value={search}
            onChange={(event) => setSearch(event.target.value)}
            placeholder="Search by restaurant, dish, cuisine or address"
            className="h-12 w-full rounded-lg border border-line bg-white pr-4 pl-11 text-[15px] focus:border-forest focus:ring-2 focus:ring-forest/15 focus:outline-none"
          />
        </label>
        <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
          <Select label="Municipality" value={filters.municipality} onChange={(municipality) => update({ municipality })} options={SECOND_DISTRICT_MUNICIPALITIES} placeholder="All municipalities" />
          <Select
            label="Food category"
            value={filters.category}
            onChange={(category) => update({ category })}
            options={(categoryData?.data ?? []).map((category) => ({ value: category.slug, label: category.name }))}
            placeholder="All categories"
          />
          <Select label="Dish prices" value={filters.budget} onChange={(budget) => update({ budget })} options={preferenceData?.options.budget_ranges ?? []} placeholder="Any price" />
          <Select label="Sort by" value={filters.sort || 'rating'} onChange={(sort) => update({ sort })} options={SORTS} />
          <label className="flex items-center gap-2 self-end pb-2 text-sm font-medium">
            <input type="checkbox" checked={filters.open_now === '1'} onChange={(event) => update({ open_now: event.target.checked ? '1' : '' })} className="size-4 accent-forest" />
            Open now
          </label>
        </div>
        {hasFilters && (
          <button
            type="button"
            onClick={() => {
              setSearch('');
              setParams({}, { replace: true });
            }}
            className="mt-3 inline-flex items-center gap-1.5 text-[13px] font-semibold text-forest hover:underline"
          >
            <ResetIcon size={13} /> Clear filters
          </button>
        )}
      </Card>

      {isLoading && !data && <LoadingPanel />}
      {error && (
        <div className="mt-7">
          <ErrorPanel error={error} />
        </div>
      )}

      {data && (
        <section className={cn('mt-7 transition-opacity', isLoading && 'opacity-60')} aria-live="polite">
          <p className="text-sm text-muted">
            {data.meta.total} {data.meta.total === 1 ? 'restaurant' : 'restaurants'} found
          </p>
          {restaurants.length === 0 ? (
            <EmptyState
              className="mt-4"
              icon={SearchIcon}
              title="No restaurants match"
              message={hasFilters ? 'Try a different search or remove some filters.' : 'No restaurants are listed yet.'}
              action={
                <Button as={Link} to="/chatbot" variant="outline">
                  Ask the DineAI assistant
                </Button>
              }
            />
          ) : (
            <>
              <div className="mt-4 grid gap-6 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                {restaurants.map((restaurant) => (
                  <RestaurantCard key={restaurant.id} restaurant={restaurant} source={SOURCES.browse} />
                ))}
              </div>
              {data.meta.last_page > 1 && (
                <Card className="mt-6">
                  <Pagination meta={data.meta} onPage={(page) => update({ page: String(page) })} />
                </Card>
              )}
            </>
          )}
        </section>
      )}
    </>
  );
}
