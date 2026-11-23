import { useCallback, useEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react';
import { Link, useSearchParams } from 'react-router';
import DistrictMap from '../../components/map/DistrictMap';
import LocationPanel from '../../components/map/LocationPanel';
import MapFilters from '../../components/map/MapFilters';
import RestaurantListItem from '../../components/map/RestaurantListItem';
import Button from '../../components/ui/Button';
import { ChevronDownIcon, ListIcon, LocateIcon, MapPinIcon, ResetIcon, SearchIcon, SlidersIcon, UtensilsIcon, XIcon } from '../../components/ui/Icons';
import { ErrorPanel, LoadingPanel, Spinner } from '../../components/ui/PageStates';
import { describeApiError } from '../../lib/api';
import { SOURCES, trackInteraction } from '../../lib/endpoints';
import { cachedGet } from '../../lib/requestCache';
import useGeolocation from '../../hooks/useGeolocation';
import { useRoadDistances, useRoadRoute } from '../../hooks/useRoadRouting';
import { cn } from '../../lib/cn';
import { municipalityLabel } from '../../lib/district';
import { restaurantTags } from '../../lib/restaurants';
import { PERSONALIZATION_PATH } from '../../lib/roles';

const NO_FILTERS = { municipality: '', category: '', budget: '' };
/** From here up the results sit in a panel beside the map; below it they open as a bottom sheet. */
const DESKTOP = '(min-width: 1024px)';
const isDesktopNow = () => window.matchMedia(DESKTOP).matches;
/** Width of the search bar and side panel, and the gap around the floating overlays (px). */
const PANEL_WIDTH = 380;
const GAP = 12;
/** Height of the search bar, and of the category chip row under it on phones (px). */
const SEARCH_HEIGHT = 48;
const CHIPS_HEIGHT = 48;

function useIsDesktop() {
  return useSyncExternalStore((onChange) => {
    const media = window.matchMedia(DESKTOP);
    media.addEventListener('change', onChange);
    return () => media.removeEventListener('change', onChange);
  }, isDesktopNow);
}

/** Case-insensitive match of every search word against what's shown for a restaurant. */
function matchesSearch(restaurant, words) {
  if (words.length === 0) return true;
  const text = [restaurant.name, restaurant.address, restaurant.municipality_label, ...restaurantTags(restaurant)].filter(Boolean).join(' ').toLowerCase();
  return words.every((word) => text.includes(word));
}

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
  const [result, setResult] = useState({
    key: null,
    restaurants: [],
    error: null,
  });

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

  return {
    ...result,
    isFetching: Boolean(filters) && result.key !== requestKey,
  };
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

/** A food category chip in the row along the top of the map. */
function CategoryChip({ selected, onClick, children }) {
  return (
    <button
      type="button"
      onClick={onClick}
      aria-pressed={selected}
      className={cn(
        'inline-flex h-9 shrink-0 items-center gap-1.5 rounded-full px-4 text-[13px] font-semibold whitespace-nowrap shadow-md shadow-ink/15 ring-1 transition-colors',
        selected ? 'bg-forest text-white ring-forest' : 'bg-white text-ink ring-line hover:bg-mint',
      )}
    >
      {children}
    </button>
  );
}

/**
 * Explore Restaurants: a full-screen map, like a maps app. A search bar and food category chips
 * float along the top; "Your location", the filters and the restaurant list sit in a panel beside
 * the map on large screens, or in a bottom sheet on phones.
 */
export default function ExploreMap() {
  const setup = useMapSetup();
  const isDesktop = useIsDesktop();
  const [filters, setFilters] = useState(null);
  const [selection, setSelection] = useState(null);
  const [query, setQuery] = useState('');
  // The panel starts open beside the map on large screens; on phones the map comes first.
  const [panelOpen, setPanelOpen] = useState(isDesktopNow);
  const [filtersOpen, setFiltersOpen] = useState(isDesktopNow);
  const [reloadKey, setReloadKey] = useState(0);
  const listItemRefs = useRef(new Map());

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
  const { restaurants: loadedRestaurants, error, isFetching } = useMapRestaurants(filters, reloadKey);

  // The search box narrows the loaded restaurants on the spot, both the pins and the list.
  const searchWords = useMemo(() => query.trim().toLowerCase().split(/\s+/).filter(Boolean), [query]);
  const restaurants = useMemo(() => loadedRestaurants.filter((restaurant) => matchesSearch(restaurant, searchWords)), [loadedRestaurants, searchWords]);

  // Select the linked restaurant once its pin has loaded, so the map flies to it and routes there.
  if (focusId && !isFetching && filters) {
    if (loadedRestaurants.some((restaurant) => restaurant.id === focusId)) setSelection({ id: focusId, source: 'link' });
    setFocusId(null);
  }
  const activeSelection = restaurants.some((restaurant) => restaurant.id === selection?.id) ? selection : null;

  const selectedRestaurant = restaurants.find((restaurant) => restaurant.id === activeSelection?.id) ?? null;
  // Road distances and routes come from the routing service, starting at the customer's live GPS position.
  const roadDistances = useRoadDistances(location.position, loadedRestaurants, location.refreshCount);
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
  // On phones the bottom sheet steps aside so the map and the restaurant's card show.
  const selectRestaurant = useCallback((id, source) => {
    setSelection({ id, source });
    if (!isDesktopNow()) setPanelOpen(false);
    trackInteraction({
      restaurantId: id,
      type: 'map_interaction',
      source: SOURCES.map,
    });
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
    trackInteraction({
      type: 'location_browse',
      municipality: municipalityFilter,
      source: SOURCES.map,
    });
  }, [municipalityFilter]);

  // A pin clicked on a large screen scrolls its card into view in the side panel.
  useEffect(() => {
    if (activeSelection?.source === 'map' && isDesktopNow()) {
      listItemRefs.current.get(activeSelection.id)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }
  }, [activeSelection]);

  if (setup.status === 'loading' || !filters) {
    return (
      <div className="flex h-full items-center justify-center p-6">
        <h1 className="sr-only">Explore Restaurants</h1>
        {setup.status === 'error' ? <ErrorPanel error={setup.error} /> : <LoadingPanel />}
      </div>
    );
  }

  const { categories, budgets, preferredMunicipality } = setup;
  const panelFilterCount = [filters.municipality, filters.budget].filter(Boolean).length;
  const canReset = Object.values(filters).some(Boolean) || Boolean(query);
  const isNarrowed = Boolean(filters.category || filters.budget || searchWords.length);
  const area = municipalityLabel(filters.municipality);
  const isEmpty = !isFetching && !error && restaurants.length === 0;
  const emptyMessage = searchWords.length
    ? `No restaurants match “${query.trim()}”.`
    : isNarrowed
      ? 'No restaurants match these filters.'
      : 'No registered restaurants in this area yet.';
  const restaurantCount = `${restaurants.length} ${restaurants.length === 1 ? 'restaurant' : 'restaurants'}`;
  const countLabel = `${restaurantCount} ${area ? `in ${area}` : 'across the 2nd District'}${distances.size ? ', nearest by road first' : ''}`;

  const resetFilters = () => {
    setQuery('');
    updateFilters(NO_FILTERS);
  };
  const retry = () => setReloadKey((key) => key + 1);
  const setCategory = (category) => updateFilters((current) => ({ ...current, category }));
  const search = (value) => {
    setQuery(value);
    if (value.trim()) setPanelOpen(true);
  };

  // How much of the map the search bar, chips and side panel cover, so pins are framed clear of them.
  const insets = {
    top: isDesktop ? GAP + SEARCH_HEIGHT : GAP + SEARCH_HEIGHT + CHIPS_HEIGHT,
    left: isDesktop && panelOpen ? GAP + PANEL_WIDTH : 0,
  };

  return (
    <div className="relative h-full w-full">
      <h1 className="sr-only">Explore Restaurants</h1>

      <DistrictMap
        restaurants={restaurants}
        municipality={filters.municipality}
        selection={activeSelection}
        location={location}
        route={route}
        insets={insets}
        onSelectRestaurant={selectRestaurant}
        onClearSelection={clearSelection}
        onSelectMunicipality={selectMunicipality}
      />

      {/* Search bar floating over the top-left corner; the account menu sits in the top-right one. */}
      <div role="search" className="absolute top-3 right-[68px] left-3 z-20" style={isDesktop ? { right: 'auto', width: PANEL_WIDTH } : undefined}>
        <div className="flex h-12 items-center gap-1 rounded-full bg-white pr-1.5 pl-4 shadow-md shadow-ink/15 ring-1 ring-line focus-within:ring-2 focus-within:ring-forest/60">
          <SearchIcon size={18} className="shrink-0 text-muted" />
          <input
            type="search"
            value={query}
            onChange={(event) => search(event.target.value)}
            placeholder={area ? `Search restaurants in ${area}` : 'Search restaurants'}
            aria-label="Search restaurants on the map"
            className="h-full min-w-0 flex-1 bg-transparent pl-2 text-[15px] text-ink outline-none placeholder:text-muted [&::-webkit-search-cancel-button]:hidden"
          />
          {query && (
            <button
              type="button"
              onClick={() => setQuery('')}
              aria-label="Clear search"
              title="Clear search"
              className="flex size-9 shrink-0 items-center justify-center rounded-full text-muted hover:bg-canvas"
            >
              <XIcon size={16} />
            </button>
          )}
          <span className="mx-0.5 h-6 w-px shrink-0 bg-line" aria-hidden="true" />
          <button
            type="button"
            onClick={() => setPanelOpen((open) => !open)}
            aria-expanded={panelOpen}
            aria-controls="map-panel"
            aria-label={panelOpen ? 'Hide the restaurant list' : 'Show the restaurant list'}
            title={panelOpen ? 'Hide the restaurant list' : 'Show the restaurant list'}
            className={cn('flex size-9 shrink-0 items-center justify-center rounded-full transition-colors', panelOpen ? 'bg-mint text-forest' : 'text-forest hover:bg-canvas')}
          >
            <ListIcon size={18} />
          </button>
        </div>
      </div>

      {/* Food category chips: under the search bar on phones, beside it on large screens. */}
      <div className="absolute inset-x-0 z-20" style={isDesktop ? { top: GAP, left: GAP * 2 + PANEL_WIDTH, right: 72 } : { top: GAP + SEARCH_HEIGHT + 2 }}>
        <div role="group" aria-label="Food category" className="no-scrollbar flex gap-2 overflow-x-auto px-3 py-1.5 lg:px-0">
          <CategoryChip selected={!filters.category} onClick={() => setCategory('')}>
            All food
          </CategoryChip>
          {categories.map((category) => (
            <CategoryChip key={category.slug} selected={filters.category === category.slug} onClick={() => setCategory(category.slug)}>
              <UtensilsIcon size={14} className="shrink-0" />
              {category.name}
            </CategoryChip>
          ))}
        </div>
      </div>

      {/* Loading, location and empty-state notices, centred over the uncovered map. */}
      <div className="pointer-events-none absolute right-0 z-20 flex flex-col items-center gap-2 px-14" style={{ top: insets.top + GAP, left: insets.left }}>
        {location.status === 'locating' && (
          <StatusChip>
            <LocateIcon size={15} className="shrink-0 animate-pulse text-gps" />
            Finding your location…
          </StatusChip>
        )}
        {/* With the panel open, its "Your location" section already shows this. */}
        {location.message && !panelOpen && (
          <StatusChip tone="error">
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

      {/* Phones: opens the list as a bottom sheet (as does the list button in the search bar). */}
      {!panelOpen && !selectedRestaurant && (
        <button
          type="button"
          onClick={() => setPanelOpen(true)}
          aria-controls="map-panel"
          aria-expanded={false}
          className="absolute bottom-4 left-1/2 z-20 inline-flex h-11 -translate-x-1/2 items-center gap-2 rounded-full bg-forest px-5 text-[13px] font-semibold text-white shadow-lg shadow-forest/30 lg:hidden"
        >
          <ListIcon size={16} />
          {isFetching ? 'Restaurants' : restaurantCount}
        </button>
      )}

      {panelOpen && (
        <aside
          id="map-panel"
          aria-label="Your location, filters and restaurants"
          className="absolute inset-x-0 bottom-0 z-30 flex max-h-[72%] flex-col overflow-hidden rounded-t-2xl bg-white shadow-2xl shadow-ink/25 ring-1 ring-line lg:rounded-2xl"
          style={
            isDesktop
              ? {
                  top: insets.top + GAP,
                  bottom: GAP,
                  left: GAP,
                  right: 'auto',
                  width: PANEL_WIDTH,
                  maxHeight: 'none',
                }
              : undefined
          }
        >
          {/* Bottom-sheet handle and close button (phones). */}
          <div className="relative flex shrink-0 items-center justify-between border-b border-line px-5 pt-4 pb-3 lg:hidden">
            <span className="absolute top-1.5 left-1/2 h-1 w-10 -translate-x-1/2 rounded-full bg-line" aria-hidden="true" />
            <p className="text-[15px] font-bold tracking-tight">Explore restaurants</p>
            <button
              type="button"
              onClick={() => setPanelOpen(false)}
              aria-label="Close the list"
              title="Close"
              className="-mr-2 flex size-9 items-center justify-center rounded-full text-muted hover:bg-canvas"
            >
              <XIcon size={18} />
            </button>
          </div>

          <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain">
            <LocationPanel location={location} selectedRestaurant={selectedRestaurant} route={route} bordered={false} className="border-b border-line p-5" />

            <section aria-labelledby="map-filters-heading" className="border-b border-line p-5">
              <div className="flex items-center justify-between gap-3">
                <button
                  type="button"
                  onClick={() => setFiltersOpen((open) => !open)}
                  aria-expanded={filtersOpen}
                  aria-controls="map-filters-body"
                  className="flex items-center gap-2"
                >
                  <SlidersIcon size={18} className="text-forest" />
                  <h2 id="map-filters-heading" className="text-lg font-bold tracking-tight">
                    Filters
                  </h2>
                  {panelFilterCount > 0 && <span className="rounded-full bg-lime px-2 py-0.5 text-[11px] font-semibold text-forest">{panelFilterCount} active</span>}
                  <ChevronDownIcon size={15} className={cn('text-muted transition-transform', filtersOpen && 'rotate-180')} />
                </button>
                <Button variant="ghost" size="sm" onClick={resetFilters} disabled={!canReset} className="disabled:opacity-40">
                  <ResetIcon size={14} />
                  Reset
                </Button>
              </div>

              {filtersOpen && (
                <div id="map-filters-body" className="mt-5">
                  <MapFilters
                    filters={filters}
                    onChange={updateFilters}
                    categories={categories}
                    budgets={budgets}
                    preferredMunicipality={preferredMunicipality}
                    showCategory={false}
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
              )}
            </section>

            <section aria-labelledby="map-results-heading" className="p-5">
              <div className="flex items-baseline justify-between gap-3">
                <h2 id="map-results-heading" className="text-lg font-bold tracking-tight">
                  Restaurants
                </h2>
                <p className="text-right text-[13px] text-muted" aria-live="polite">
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
                      ? 'Try another search, food category or budget, or reset the filters.'
                      : 'Restaurants appear on the map once they’re registered with their location.'}
                  </p>
                  {canReset && (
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
            </section>
          </div>
        </aside>
      )}
    </div>
  );
}
