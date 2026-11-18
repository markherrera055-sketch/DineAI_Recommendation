import { useCallback, useRef, useState } from 'react';
import { cn } from '../../lib/cn';
import { loadSavedMapType, MAP_TYPES, saveMapType } from '../../lib/mapLayers';
import { ExpandIcon, LocateIcon, ResetIcon } from '../ui/Icons';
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

/**
 * The Explore Map: a clean Leaflet map of the 2nd District with restaurant pins, the customer's
 * GPS position (once shared), the road route to the selected restaurant, a legend, and the
 * selected restaurant's details (with road distance and travel time) docked at the bottom.
 *
 * `selection` is `{ id, source }`. `location` is the result of `useGeolocation()`, and
 * `route` the result of `useRoadRoute()` for the selected restaurant.
 */
export default function DistrictMap({ restaurants, municipality, selection, location, route, onSelectRestaurant, onClearSelection, onSelectMunicipality, children }) {
  const [mapType, setMapType] = useState(loadSavedMapType);
  const mapRef = useRef(null);
  const controlsRef = useRef(null);
  const legendRef = useRef(null);
  const cardRef = useRef(null);
  const { status, position, locate, refresh, refreshing, refreshCount } = location;
  const canLocate = status !== 'unsupported' && status !== 'insecure';
  const selectedRestaurant = restaurants.find((restaurant) => restaurant.id === selection?.id) ?? null;

  const changeMapType = (id) => {
    setMapType(id);
    saveMapType(id);
  };

  // How far the controls reach down from the top, and the card/legend up from the bottom.
  const getInsets = useCallback(() => {
    const bottomOverlays = [cardRef.current, legendRef.current].filter((node) => node && node.offsetParent);
    const controls = controlsRef.current;
    return {
      top: controls ? controls.offsetTop + controls.offsetHeight + OVERLAY_GAP : undefined,
      bottom: bottomOverlays.length ? Math.max(...bottomOverlays.map((node) => node.offsetParent.clientHeight - node.offsetTop)) + OVERLAY_GAP : undefined,
    };
  }, []);

  return (
    <div className="relative isolate h-full w-full overflow-hidden rounded-2xl" role="region" aria-label="Map of restaurants in Oriental Mindoro’s 2nd District">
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

      {/* A single row on phones, a column from `sm` up. */}
      <div ref={controlsRef} className="absolute top-3 right-3 z-[1000] flex items-start gap-2 sm:flex-col sm:items-end">
        <BaseMapSwitch value={mapType} onChange={changeMapType} />
        {canLocate && (
          <MapControlButton
            icon={LocateIcon}
            label={position ? 'Show my location' : status === 'locating' ? 'Locating…' : 'My location'}
            onClick={() => (position ? mapRef.current?.showUser() : locate())}
            disabled={status === 'locating'}
          />
        )}
        {canLocate && position && (
          <MapControlButton icon={ResetIcon} label={refreshing ? 'Refreshing…' : 'Refresh location'} onClick={refresh} disabled={refreshing} />
        )}
        <MapControlButton icon={ExpandIcon} label="Full district" onClick={() => mapRef.current?.showDistrict()} />
      </div>

      <div ref={legendRef} className={cn('absolute bottom-3 left-3 z-[1000] w-[190px] max-sm:w-auto', selectedRestaurant && 'max-sm:hidden')}>
        <MapLegend />
      </div>

      {selectedRestaurant && (
        <RestaurantInfoCard
          ref={cardRef}
          key={selectedRestaurant.id}
          restaurant={selectedRestaurant}
          route={route}
          locationStatus={status}
          onLocate={canLocate ? locate : undefined}
          onClose={onClearSelection}
          className="absolute inset-x-3 bottom-3 z-[1001] sm:left-auto sm:w-[360px]"
        />
      )}

      {children}
    </div>
  );
}
