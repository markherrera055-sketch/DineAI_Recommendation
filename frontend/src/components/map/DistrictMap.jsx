import { latLngBounds } from 'leaflet';
import { useCallback, useEffect, useRef, useState } from 'react';
import { GeoJSON, MapContainer, Marker, Pane, Popup, TileLayer } from 'react-leaflet';
import { Link } from 'react-router';
import { BOUNDARY_ATTRIBUTION, DISTRICT_BOUNDS, DISTRICT_GEOJSON, MUNICIPALITIES, MUNICIPALITY_BOUNDS } from '../../lib/district';
import { formatPrice, formatPriceRange, restaurantTags } from '../../lib/restaurants';
import { ArrowRightIcon, ExpandIcon, MapPinIcon } from '../ui/Icons';
import { municipalityLabelIcon, RESTAURANT_ICON, SELECTED_RESTAURANT_ICON } from './markers';

export const OSM_ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noreferrer">OpenStreetMap</a> contributors';
export const OSM_TILE_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';

// Keep panning near the district without boxing it in tightly.
const MAX_BOUNDS = latLngBounds(DISTRICT_BOUNDS).pad(0.6);
const FIT_OPTIONS = { padding: [28, 28], duration: 0.6 };
const FOCUS_ZOOM = 15;

function RestaurantPopup({ restaurant }) {
  const tags = restaurantTags(restaurant);
  const priceRange = formatPriceRange(restaurant.price_range);

  return (
    <div className="w-[230px] text-ink">
      <p className="text-[11px] font-semibold tracking-wide text-tangerine uppercase">{restaurant.municipality_label}</p>
      <h3 className="mt-1 text-base leading-snug font-bold">{restaurant.name}</h3>
      {tags.length > 0 && <p className="mt-0.5 text-[13px] text-muted">{tags.join(' • ')}</p>}
      {restaurant.address && (
        <p className="mt-2 flex gap-1.5 text-[13px] text-ink">
          <MapPinIcon size={14} className="mt-0.5 shrink-0 text-forest" />
          {restaurant.address}
        </p>
      )}
      {restaurant.menu_highlights.length > 0 && (
        <ul className="mt-3 border-t border-line">
          {restaurant.menu_highlights.map((dish) => (
            <li key={dish.name} className="flex justify-between gap-3 border-b border-line py-1.5 text-[13px]">
              <span>{dish.name}</span>
              <span className="font-semibold whitespace-nowrap text-forest">{formatPrice(dish.price)}</span>
            </li>
          ))}
        </ul>
      )}
      {priceRange && <p className="mt-2 text-[12px] text-muted">Menu prices: {priceRange}</p>}
      <Link to={`/restaurants/${restaurant.id}`} className="mt-3 inline-flex items-center gap-1 text-[13px] font-semibold text-forest hover:underline">
        View details <ArrowRightIcon size={13} />
      </Link>
    </div>
  );
}

/**
 * Interactive map of the 2nd District: municipal boundaries, labels and restaurant pins.
 *
 * `selection` is `{ id, source }`; a selection coming from the list flies to the pin and
 * opens its popup, while one from a pin click leaves the view alone.
 */
export default function DistrictMap({ restaurants, municipality, selection, onSelectRestaurant, onDeselectRestaurant, onSelectMunicipality, children }) {
  const [map, setMap] = useState(null);
  const markerRefs = useRef(new Map());

  const boundaryStyle = useCallback(
    (feature) => {
      const active = feature.properties.slug === municipality;
      const dimmed = Boolean(municipality) && !active;
      return {
        color: '#195F49',
        weight: active ? 3 : 1.5,
        opacity: dimmed ? 0.45 : 0.9,
        fillColor: active ? '#C8E58A' : '#E8F1E3',
        fillOpacity: active ? 0.35 : dimmed ? 0.05 : 0.2,
      };
    },
    [municipality],
  );

  const showDistrict = useCallback(() => map?.flyToBounds(DISTRICT_BOUNDS, FIT_OPTIONS), [map]);

  // Frame the chosen municipality, or the whole district for "All municipalities".
  useEffect(() => {
    map?.flyToBounds(MUNICIPALITY_BOUNDS[municipality] ?? DISTRICT_BOUNDS, FIT_OPTIONS);
  }, [map, municipality]);

  useEffect(() => {
    if (!map || selection?.source !== 'list') return undefined;
    const marker = markerRefs.current.get(selection.id);
    if (!marker) return undefined;

    const open = () => marker.openPopup();
    map.once('moveend', open);
    map.flyTo(marker.getLatLng(), Math.max(map.getZoom(), FOCUS_ZOOM), { duration: 0.6 });
    return () => map.off('moveend', open);
  }, [map, selection]);

  const setMarkerRef = (id) => (marker) => {
    if (marker) markerRefs.current.set(id, marker);
    else markerRefs.current.delete(id);
  };

  return (
    <div className="relative isolate h-full w-full overflow-hidden rounded-2xl" role="region" aria-label="Map of Oriental Mindoro’s 2nd District">
      <MapContainer
        ref={setMap}
        bounds={DISTRICT_BOUNDS}
        boundsOptions={{ padding: FIT_OPTIONS.padding }}
        maxBounds={MAX_BOUNDS}
        minZoom={8}
        maxZoom={19}
        className="h-full w-full bg-mint"
      >
        <TileLayer url={OSM_TILE_URL} attribution={OSM_ATTRIBUTION} maxZoom={19} />

        <GeoJSON
          data={DISTRICT_GEOJSON}
          style={boundaryStyle}
          attribution={BOUNDARY_ATTRIBUTION}
          eventHandlers={{ click: (event) => onSelectMunicipality(event.layer.feature.properties.slug) }}
        />

        {/* Labels sit above the boundaries but below restaurant pins and let clicks through. */}
        <Pane name="municipality-labels" style={{ zIndex: 450 }}>
          {MUNICIPALITIES.map((item) => (
            <Marker
              key={item.value}
              position={item.labelPoint}
              icon={municipalityLabelIcon(item.label, item.value === municipality)}
              interactive={false}
              keyboard={false}
            />
          ))}
        </Pane>

        {restaurants.map((restaurant) => {
          const selected = selection?.id === restaurant.id;
          return (
            <Marker
              key={restaurant.id}
              ref={setMarkerRef(restaurant.id)}
              position={[restaurant.latitude, restaurant.longitude]}
              icon={selected ? SELECTED_RESTAURANT_ICON : RESTAURANT_ICON}
              zIndexOffset={selected ? 1000 : 0}
              title={restaurant.name}
              alt={restaurant.name}
              eventHandlers={{
                click: () => onSelectRestaurant(restaurant.id, 'map'),
                popupclose: () => onDeselectRestaurant(restaurant.id),
              }}
            >
              <Popup className="dineai-popup" minWidth={230} maxWidth={260}>
                <RestaurantPopup restaurant={restaurant} />
              </Popup>
            </Marker>
          );
        })}
      </MapContainer>

      <button
        type="button"
        onClick={showDistrict}
        className="absolute top-3 right-3 z-[1000] inline-flex h-9 items-center gap-1.5 rounded-lg bg-white px-3 text-[13px] font-semibold text-forest shadow-md shadow-ink/10 ring-1 ring-line hover:bg-mint"
      >
        <ExpandIcon size={14} />
        <span>Full district</span>
      </button>

      {children}
    </div>
  );
}
