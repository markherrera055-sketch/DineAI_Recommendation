import { useCallback, useEffect, useRef, useState } from 'react';
import { cn } from '../../lib/cn';
import { loadSavedMapType, MAP_TYPES, saveMapType } from '../../lib/mapLayers';
import { ExpandIcon, LocateIcon, MinusIcon, PlusIcon, ResetIcon } from '../ui/Icons';
import DistrictLeafletMap from './DistrictLeafletMap';
import { MapControlButton } from './MapControls';
import MapLegend from './MapLegend';
import RestaurantInfoCard from './RestaurantInfoCard';

/** Gap kept between framed markers and the overlays around them. */
const OVERLAY_GAP = 16;

/** Two-option Map / Satellite switch. Switching only swaps tiles. */
function BaseMapSwitch({ value, onChange }) {
  return (
    <div role="radiogroup" aria-label="Base map" className="flex rounded-lg bg-white p-0.5 shadow-md shadow-ink/10 ring-1 ring-line">
      {MAP_TYPES.map((type) => (
        <button
          key={type.id}
          type="button"
          role="radio"
          aria-checked={value === type.id}
          onClick={() => onChange(type.id)}
          className={cn('h-8 rounded-md px-2.5 text-[12px] font-semibold transition-colors', value === type.id ? 'bg-forest text-white' : 'text-forest hover:bg-mint')}
        >
          {type.label}
        </button>
      ))}
    </div>
  );
}

/** Zoom in / out, stacked like the other map controls. */
function ZoomButtons({ onZoomIn, onZoomOut }) {
  const button = 'flex size-9 items-center justify-center text-forest transition-colors hover:bg-mint';
  return (
    <div className="flex flex-col overflow-hidden rounded-lg bg-white shadow-md shadow-ink/10 ring-1 ring-line">
      <button type="button" title="Zoom in" aria-label="Zoom in" onClick={onZoomIn} className={button}>
        <PlusIcon size={16} />
      </button>
      <span className="mx-1.5 h-px bg-line" aria-hidden="true" />
      <button type="button" title="Zoom out" aria-label="Zoom out" onClick={onZoomOut} className={button}>
        <MinusIcon size={16} />
      </button>
    </div>
  );
}

/**
 * The Explore Map: a full-screen Leaflet map of the 2nd District with restaurant pins, the
 * customer's GPS position (once shared), the road route to the selected restaurant, a legend, and
 * the selected restaurant's details (with road distance and travel time) docked at the bottom.
 *
 * `selection` is `{ id, source }`. `location` is the result of `useGeolocation()`, and
 * `route` the result of `useRoadRoute()` for the selected restaurant. `insets` (pixels) is how
 * much of the map the page's own overlays cover: `top` (search bar, chips) and `left` (side panel).
 */
export default function DistrictMap({ restaurants, municipality, selection, location, route, insets, onSelectRestaurant, onClearSelection, onSelectMunicipality, children }) {
  const [mapType, setMapType] = useState(loadSavedMapType);
  const mapRef = useRef(null);
  const legendRef = useRef(null);
  const cardRef = useRef(null);
  const insetsRef = useRef(insets);
  useEffect(() => {
    insetsRef.current = insets;
  });
  const { status, position, locate, refresh, refreshing, refreshCount } = location;
  const canLocate = status !== 'unsupported' && status !== 'insecure';
  const selectedRestaurant = restaurants.find((restaurant) => restaurant.id === selection?.id) ?? null;
  // The legend and the restaurant card sit at the bottom-left, beside the page's side panel.
  const bottomLeft = { left: (insets?.left ?? 0) + 12 };

  const changeMapType = (id) => {
    setMapType(id);
    saveMapType(id);
  };

  // How far the page's overlays reach in from the top and left, and the card/legend up from the bottom.
  const getInsets = useCallback(() => {
    const bottomOverlays = [cardRef.current, legendRef.current].filter((node) => node && node.offsetParent);
    const { top, left } = insetsRef.current ?? {};
    return {
      top: top != null ? top + OVERLAY_GAP : undefined,
      left,
      bottom: bottomOverlays.length ? Math.max(...bottomOverlays.map((node) => node.offsetParent.clientHeight - node.offsetTop)) + OVERLAY_GAP : undefined,
    };
  }, []);

  return (
    <div className="relative isolate h-full w-full overflow-hidden" role="region" aria-label="Map of restaurants in Oriental Mindoro’s 2nd District">
      <DistrictLeafletMap
        ref={mapRef}
        restaurants={restaurants}
        municipality={municipality}
        selection={selection}
        mapType={mapType}
        userLocation={position}
        route={route}
        refreshCount={refreshCount}
        getInsets={getInsets}
        onSelectRestaurant={onSelectRestaurant}
        onClearSelection={onClearSelection}
        onSelectMunicipality={onSelectMunicipality}
      />

      {/* Bottom-right column, as in a maps app. On phones it makes way for the restaurant card. */}
      <div className={cn('absolute right-3 bottom-7 z-[1000] flex flex-col items-end gap-2', selectedRestaurant && 'max-sm:hidden')}>
        <BaseMapSwitch value={mapType} onChange={changeMapType} />
        <MapControlButton icon={ExpandIcon} label="Full district" iconOnly onClick={() => mapRef.current?.showDistrict()} />
        {canLocate && position && <MapControlButton icon={ResetIcon} label={refreshing ? 'Refreshing…' : 'Refresh location'} iconOnly onClick={refresh} disabled={refreshing} />}
        {canLocate && (
          <MapControlButton
            icon={LocateIcon}
            label={position ? 'Show my location' : status === 'locating' ? 'Locating…' : 'My location'}
            iconOnly
            onClick={() => (position ? mapRef.current?.showUser() : locate())}
            disabled={status === 'locating'}
          />
        )}
        <ZoomButtons onZoomIn={() => mapRef.current?.zoomIn()} onZoomOut={() => mapRef.current?.zoomOut()} />
      </div>

      {!selectedRestaurant && (
        <div ref={legendRef} style={bottomLeft} className="absolute bottom-3 z-[1000] w-[190px] max-sm:w-auto">
          <MapLegend />
        </div>
      )}

      {selectedRestaurant && (
        <RestaurantInfoCard
          ref={cardRef}
          key={selectedRestaurant.id}
          restaurant={selectedRestaurant}
          route={route}
          locationStatus={status}
          onLocate={canLocate ? locate : undefined}
          onClose={onClearSelection}
          style={bottomLeft}
          className="absolute right-3 bottom-3 z-[1001] sm:right-auto sm:w-[360px]"
        />
      )}

      {children}
    </div>
  );
}
