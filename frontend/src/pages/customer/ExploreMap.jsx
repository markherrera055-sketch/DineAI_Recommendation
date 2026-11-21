import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import DistrictMap from '../../components/map/DistrictMap';
import LocationPanel from '../../components/map/LocationPanel';
import MapFilters from '../../components/map/MapFilters';
import RestaurantListItem from '../../components/map/RestaurantListItem';
import Button from '../../components/ui/Button';
import Card from '../../components/ui/Card';
import { ChevronDownIcon, LocateIcon, MapPinIcon, ResetIcon, SlidersIcon } from '../../components/ui/Icons';
import { ErrorPanel, LoadingPanel, PageHeader, Spinner } from '../../components/ui/PageStates';
import { describeApiError } from '../../lib/api';
import { SOURCES, trackInteraction } from '../../lib/endpoints';
import { cachedGet } from '../../lib/requestCache';
import useGeolocation from '../../hooks/useGeolocation';
import { useRoadDistances, useRoadRoute } from '../../hooks/useRoadRouting';
import { cn } from '../../lib/cn';
import { municipalityLabel } from '../../lib/district';
import { PERSONALIZATION_PATH } from '../../lib/roles';

const NO_FILTERS = { municipality: '', category: '', budget: '' };

/** Category and budget choices, plus the customer's saved municipality (if it's in the 2nd District). */
function useMapSetup() {
  const [setup, setSetup] = useState({ status: 'loading' });

  useEffect(() => {
    let active = true;

    Promise.all([cachedGet('/api/food-categories'), cachedGet('/api/user/preferences')])
      .then(([categoryList, preferences]) => {
        if (!active) return;
        const saved = preferences.data?.preferred_location;
        setSetup({
          status: 'ready',
          categories: categoryList.data,
          budgets: preferences.options.budget_ranges,
          preferredMunicipality: municipalityLabel(saved) ? saved : '',
        });
      })
      .catch((error) => active && setSetup({ status: 'error', error }));

    return () => {
      active = false;
    };
  }, []);

  return setup;
}

/** Restaurants for the current filters. Keeps the previous results on screen while a new request runs. */
function useMapRestaurants(filters, reloadKey) {
  const requestKey = filters && `${filters.municipality}|${filters.category}|${filters.budget}|${reloadKey}`;
  const [result, setResult] = useState({ key: null, restaurants: [], error: null });

  useEffect(() => {
    if (!filters) return undefined;
    let active = true;
    const query = new URLSearchParams(Object.entries(filters).filter(([, value]) => value)).toString();

    // Never cached; identical requests made at the same moment share one response.
    cachedGet(query ? `/api/restaurants/map?${query}` : '/api/restaurants/map', { force: reloadKey > 0 })
      .then((data) => active && setResult({ key: requestKey, restaurants: data.data, error: null }))
      .catch((error) => active && setResult({ key: requestKey, restaurants: [], error }));

    return () => {
      active = false;
    };
  }, [filters, requestKey, reloadKey]);

  return { ...result, isFetching: Boolean(filters) && result.key !== requestKey };
}

function StatusChip({ children, tone = 'default', className }) {
  return (
    <div
      role="status"
      className={cn(
        'pointer-events-auto inline-flex max-w-full items-center gap-2 rounded-xl px-3.5 py-2.5 text-[13px] font-medium shadow-md shadow-ink/10 ring-1',
        tone === 'error' ? 'bg-danger-soft text-danger ring-danger/20' : 'bg-white text-ink ring-line',
        className,
      )}
    >
      {children}
    </div>
  );
}

export default function ExploreMap() {
  const setup = useMapSetup();
  const [filters, setFilters] = useState(null);
  const [selection, setSelection] = useState(null);
  const [filtersOpen, setFiltersOpen] = useState(false);
  const [reloadKey, setReloadKey] = useState(0);
  const listItemRefs = useRef(new Map());
  const mapSectionRef = useRef(null);

  // "Open in maps" on a restaurant page links here with ?restaurant=<id>&municipality=<slug>.
  const [searchParams] = useSearchParams();
  const [focusId, setFocusId] = useState(() => Number(searchParams.get('restaurant')) || null);
  const linkedMunicipality = municipalityLabel(searchParams.get('municipality')) ? searchParams.get('municipality') : null;

  // Start from the linked restaurant's municipality, else the customer's saved one (or the whole
  // district when a restaurant is linked without one). Filters are view-only and never saved back.
  if (setup.status === 'ready' && filters === null) {
    const municipality = linkedMunicipality ?? (focusId ? '' : setup.preferredMunicipality);
    setFilters({ ...NO_FILTERS, municipality });
  }

  const location = useGeolocation();
  const { restaurants, error, isFetching } = useMapRestaurants(filters, reloadKey);

  // Select the linked restaurant once its pin has loaded, so the map flies to it and routes there.
  if (focusId && !isFetching && filters) {
    if (restaurants.some((restaurant) => restaurant.id === focusId)) setSelection({ id: focusId, source: 'link' });
    setFocusId(null);
  }
  const activeSelection = restaurants.some((restaurant) => restaurant.id === selection?.id) ? selection : null;

  const selectedRestaurant = restaurants.find((restaurant) => restaurant.id === activeSelection?.id) ?? null;
  // Road distances and routes come from the routing service, starting at the customer's live GPS position.
  const roadDistances = useRoadDistances(location.position, restaurants, location.refreshCount);
  const route = useRoadRoute(location.position, selectedRestaurant, location.refreshCount);
  const { distances } = roadDistances;
  // With road distances the list runs nearest (by road) first; otherwise it keeps the server's A–Z order.
  const listedRestaurants = useMemo(() => {
    if (distances.size === 0) return restaurants;
    const far = Number.POSITIVE_INFINITY;
    return [...restaurants].sort((a, b) => (distances.get(a.id)?.distance ?? far) - (distances.get(b.id)?.distance ?? far));
  }, [restaurants, distances]);

  // New filters mean a new result set, so any selected pin is dropped rather than revived later.
  const updateFilters = useCallback((update) => {
    setFilters(update);
    setSelection(null);
  }, []);
  // A pin or list card the customer picked (not one opened from a restaurant page link).
  const selectRestaurant = useCallback((id, source) => {
    setSelection({ id, source });
    trackInteraction({ restaurantId: id, type: 'map_interaction', source: SOURCES.map });
  }, []);
  const clearSelection = useCallback(() => setSelection(null), []);
  const selectMunicipality = useCallback((municipality) => updateFilters((current) => ({ ...current, municipality })), [updateFilters]);

  // A municipality the customer chose (not the starting one) counts as exploring that area.
  // It is an interest, never treated as where the customer is.
  const shownMunicipality = useRef(undefined);
  const municipalityFilter = filters?.municipality;
  useEffect(() => {
    if (municipalityFilter === undefined) return;
    const previous = shownMunicipality.current;
    shownMunicipality.current = municipalityFilter;
    if (previous === undefined || !municipalityFilter || municipalityFilter === previous) return;
    trackInteraction({ type: 'location_browse', municipality: municipalityFilter, source: SOURCES.map });
  }, [municipalityFilter]);

  // A pin clicked on desktop scrolls its card into view beside the map. On smaller screens the
  // list sits below the map, so choosing from the list brings the map back into view instead.
  useEffect(() => {
    if (!activeSelection) return;
    const desktop = window.matchMedia('(min-width: 1024px)').matches;
    if (activeSelection.source === 'map' && desktop) {
      listItemRefs.current.get(activeSelection.id)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    } else if (activeSelection.source !== 'map' && !desktop) {
      mapSectionRef.current?.scrollIntoView({ block: 'center', behavior: 'smooth' });
    }
  }, [activeSelection]);

  if (setup.status === 'loading' || !filters) {
    return (
      <>
        <PageHeader title="Explore Restaurants" subtitle="Discover restaurants across Oriental Mindoro’s 2nd District." />
        {setup.status === 'error' ? (
          <div className="mt-7">
            <ErrorPanel error={setup.error} />
          </div>
        ) : (
          <LoadingPanel />
        )}
      </>
    );
  }

  const { categories, budgets, preferredMunicipality } = setup;
  const activeFilterCount = Object.values(filters).filter(Boolean).length;
  const isNarrowed = Boolean(filters.category || filters.budget);
  const area = municipalityLabel(filters.municipality);
  const isEmpty = !isFetching && !error && restaurants.length === 0;
  const emptyMessage = isNarrowed ? 'No restaurants match these filters.' : 'No registered restaurants in this area yet.';
  const countLabel = `${restaurants.length} ${restaurants.length === 1 ? 'restaurant' : 'restaurants'} ${area ? `in ${area}` : 'across the 2nd District'}${distances.size ? ', nearest by road first' : ''}`;

  const resetFilters = () => updateFilters(NO_FILTERS);
  const retry = () => setReloadKey((key) => key + 1);

  return (
    <>
      <PageHeader title="Explore Restaurants" subtitle="Discover restaurants across Oriental Mindoro’s 2nd District." />

      <div className="mt-7 grid gap-6 lg:grid-cols-[340px_minmax(0,1fr)] lg:grid-rows-[auto_auto_1fr] xl:grid-cols-[380px_minmax(0,1fr)]">
        <LocationPanel
          location={location}
          selectedRestaurant={selectedRestaurant}
          route={route}
          className="p-5 lg:col-start-1 lg:row-start-1"
        />

        <Card as="section" aria-labelledby="map-filters-heading" className="p-5 lg:col-start-1 lg:row-start-2">
          <div className="flex items-center justify-between gap-3">
            <div className="flex items-center gap-2">
              <SlidersIcon size={18} className="text-forest" />
              <h2 id="map-filters-heading" className="text-lg font-bold tracking-tight">
                Filters
              </h2>
              {activeFilterCount > 0 && (
                <span className="rounded-full bg-lime px-2 py-0.5 text-[11px] font-semibold text-forest">{activeFilterCount} active</span>
              )}
            </div>
            <Button variant="ghost" size="sm" onClick={resetFilters} disabled={activeFilterCount === 0} className="disabled:opacity-40">
              <ResetIcon size={14} />
              Reset filters
            </Button>
          </div>

          <button
            type="button"
            onClick={() => setFiltersOpen((open) => !open)}
            aria-expanded={filtersOpen}
            aria-controls="map-filters-body"
            className="mt-4 flex h-10 w-full items-center justify-center gap-1.5 rounded-lg border border-line text-[13px] font-semibold text-forest lg:hidden"
          >
            {filtersOpen ? 'Hide filters' : 'Show filters'}
            <ChevronDownIcon size={15} className={cn('transition-transform', filtersOpen && 'rotate-180')} />
          </button>

          <div id="map-filters-body" className={cn('mt-5', filtersOpen ? 'block' : 'hidden lg:block')}>
            <MapFilters
              filters={filters}
              onChange={updateFilters}
              categories={categories}
              budgets={budgets}
              preferredMunicipality={preferredMunicipality}
            />
            <p className="mt-6 rounded-lg bg-mint px-3.5 py-3 text-[13px] text-forest">
              {preferredMunicipality ? (
                <>
                  We started with your saved municipality, <strong>{municipalityLabel(preferredMunicipality)}</strong>.{' '}
                </>
              ) : null}
              Map filters are only for browsing and won’t change your food preferences.{' '}
              <Link to={PERSONALIZATION_PATH} className="font-semibold underline">
                Edit preferences
              </Link>
            </p>
          </div>
        </Card>

        <section
          ref={mapSectionRef}
          aria-label="Restaurant map"
          className="h-[62vh] min-h-[380px] rounded-2xl border border-line bg-white p-1.5 lg:sticky lg:top-6 lg:col-start-2 lg:row-span-3 lg:row-start-1 lg:h-[calc(100vh-3rem)] lg:max-h-[780px] lg:min-h-[560px] lg:self-start"
        >
          <DistrictMap
            restaurants={restaurants}
            municipality={filters.municipality}
            selection={activeSelection}
            location={location}
            route={route}
            onSelectRestaurant={selectRestaurant}
            onClearSelection={clearSelection}
            onSelectMunicipality={selectMunicipality}
          >
            <div className="pointer-events-none absolute inset-x-14 top-3 z-[1000] flex flex-col items-center gap-2 max-sm:top-14 sm:inset-x-36">
              {location.status === 'locating' && (
                <StatusChip>
                  <LocateIcon size={15} className="shrink-0 animate-pulse text-gps" />
                  Finding your location…
                </StatusChip>
              )}
              {/* On large screens the "Your location" panel beside the map already shows this. */}
              {location.message && (
                <StatusChip tone="error" className="lg:hidden">
                  <span>{location.message}</span>
                </StatusChip>
              )}
              {location.refreshing && (
                <StatusChip>
                  <LocateIcon size={15} className="shrink-0 animate-pulse text-gps" />
                  Refreshing your location…
                </StatusChip>
              )}
              {isFetching ? (
                <StatusChip>
                  <Spinner label="Loading restaurants…" />
                </StatusChip>
              ) : error ? (
                <StatusChip tone="error">
                  {describeApiError(error).message}
                  <button type="button" onClick={retry} className="font-semibold underline">
                    Retry
                  </button>
                </StatusChip>
              ) : isEmpty ? (
                <StatusChip>
                  <MapPinIcon size={15} className="shrink-0 text-tangerine" />
                  {emptyMessage}
                </StatusChip>
              ) : null}
            </div>
          </DistrictMap>
        </section>

        <Card as="section" aria-labelledby="map-results-heading" className="p-5 lg:col-start-1 lg:row-start-3 lg:self-start">
          <div className="flex items-baseline justify-between gap-3">
            <h2 id="map-results-heading" className="text-lg font-bold tracking-tight">
              Restaurants
            </h2>
            <p className="text-[13px] text-muted" aria-live="polite">
              {isFetching ? 'Updating…' : error ? '' : countLabel}
            </p>
          </div>
          {roadDistances.status === 'error' && !error && (
            <p role="status" className="mt-3 rounded-lg bg-mango/30 px-3.5 py-2.5 text-[12px] text-ink">
              Road distances for the list aren’t available right now. {roadDistances.message}{' '}
              <button type="button" onClick={roadDistances.retry} className="font-semibold underline">
                Retry
              </button>
            </p>
          )}

          {error && !isFetching ? (
            <div className="mt-4 rounded-xl border border-danger/20 bg-danger-soft px-4 py-5 text-center">
              <p className="text-sm font-semibold text-danger">We couldn’t load restaurants.</p>
              <p className="mt-1 text-[13px] text-danger">{describeApiError(error).message}</p>
              <Button size="sm" variant="outline" onClick={retry} className="mt-4">
                Try again
              </Button>
            </div>
          ) : isEmpty ? (
            <div className="mt-4 rounded-xl border border-dashed border-line px-4 py-8 text-center">
              <MapPinIcon size={22} className="mx-auto text-tangerine" />
              <p className="mt-2 text-sm font-semibold">{emptyMessage}</p>
              <p className="mt-1 text-[13px] text-muted">
                {isNarrowed
                  ? 'Try another food category or budget, or reset the filters.'
                  : 'Restaurants appear on the map once they’re registered with their location.'}
              </p>
              {activeFilterCount > 0 && (
                <Button size="sm" variant="outline" onClick={resetFilters} className="mt-4">
                  <ResetIcon size={14} />
                  Reset filters
                </Button>
              )}
            </div>
          ) : restaurants.length === 0 ? (
            <div className="flex min-h-[120px] items-center justify-center">
              <Spinner />
            </div>
          ) : (
            <ul className={cn('mt-4 space-y-3 transition-opacity', isFetching && 'opacity-50')}>
              {listedRestaurants.map((restaurant) => (
                <RestaurantListItem
                  key={restaurant.id}
                  ref={(node) => (node ? listItemRefs.current.set(restaurant.id, node) : listItemRefs.current.delete(restaurant.id))}
                  restaurant={restaurant}
                  selected={activeSelection?.id === restaurant.id}
                  road={distances.get(restaurant.id) ?? null}
                  onSelect={() => selectRestaurant(restaurant.id, 'list')}
                />
              ))}
            </ul>
          )}
        </Card>
      </div>
    </>
  );
}
