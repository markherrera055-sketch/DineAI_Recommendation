import { useCallback, useEffect, useImperativeHandle, useRef, useState } from 'react';
import { GeoJSON, MapContainer, Marker, Pane, Popup, TileLayer, useMapEvents } from 'react-leaflet';
import { BOUNDARY_ATTRIBUTION, DISTRICT_BOUNDS, DISTRICT_GEOJSON, MAX_BOUNDS, MUNICIPALITIES, MUNICIPALITY_BOUNDS } from '../../lib/district';
import { boundaryColors, leafletTileUrl, mapTypeById } from '../../lib/mapLayers';
import { municipalityLabelIcon, RESTAURANT_ICON, SELECTED_RESTAURANT_ICON } from './markers';
import RestaurantPopup from './RestaurantPopup';

const FIT_OPTIONS = { padding: [28, 28], duration: 0.6 };
const FOCUS_ZOOM = 15;

/** Room kept clear of the map controls (icon-only on phones, labelled from `sm`) when a popup pans into view. */
const popupPaddingTopRight = () => (window.matchMedia('(min-width: 640px)').matches ? [150, 12] : [58, 12]);

/** Reports where the camera ends up, and turns map clicks into Street View picks. */
function MapEvents({ picking, onPick, onViewChange }) {
  useMapEvents({
    click: (event) => picking && onPick({ lat: event.latlng.lat, lng: event.latlng.lng }),
    moveend: (event) => {
      const center = event.target.getCenter();
      onViewChange?.({ center: [center.lat, center.lng], zoom: event.target.getZoom() });
    },
  });
  return null;
}

/**
 * The 2D (Leaflet) Explore Map: base tiles for the chosen map type, municipal boundaries,
 * labels and restaurant pins.
 *
 * `selection` is `{ id, source }`; a selection coming from the list flies to the pin and
 * opens its popup, while one from a pin click leaves the view alone.
 */
export default function DistrictMap2D({
  ref,
  restaurants,
  municipality,
  selection,
  mapType,
  picking,
  initialView,
  onViewChange,
  onSelectRestaurant,
  onDeselectRestaurant,
  onSelectMunicipality,
  onPick,
  onStreetView,
}) {
  const [map, setMap] = useState(null);
  const markerRefs = useRef(new Map());
  // When returning from 3D the camera is restored instead of re-framing the municipality.
  const [startView] = useState(initialView);
  const fittedRef = useRef(initialView ? municipality : null);
  const layer = mapTypeById(mapType);

  const boundaryStyle = useCallback(
    (feature) => {
      const active = feature.properties.slug === municipality;
      const colors = boundaryColors({ active, dimmed: Boolean(municipality) && !active, imagery: layer.imagery });
      return {
        color: colors.line,
        weight: colors.lineWidth,
        opacity: colors.lineOpacity,
        fillColor: colors.fill,
        fillOpacity: colors.fillOpacity,
      };
    },
    [municipality, layer.imagery],
  );

  useImperativeHandle(ref, () => ({ showDistrict: () => map?.flyToBounds(DISTRICT_BOUNDS, FIT_OPTIONS) }), [map]);

  // Frame the chosen municipality, or the whole district for "All municipalities".
  useEffect(() => {
    if (!map || fittedRef.current === municipality) return;
    fittedRef.current = municipality;
    map.flyToBounds(MUNICIPALITY_BOUNDS[municipality] ?? DISTRICT_BOUNDS, FIT_OPTIONS);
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
    <MapContainer
      ref={setMap}
      {...(startView ? { center: startView.center, zoom: startView.zoom } : { bounds: DISTRICT_BOUNDS, boundsOptions: { padding: FIT_OPTIONS.padding } })}
      maxBounds={MAX_BOUNDS}
      minZoom={8}
      maxZoom={19}
      className="h-full w-full bg-mint"
    >
      {/* Keyed by map type so the attribution follows the tiles. */}
      <TileLayer
        key={layer.id}
        url={leafletTileUrl(layer)}
        subdomains="abc"
        attribution={layer.attribution}
        maxNativeZoom={layer.maxNativeZoom}
        maxZoom={19}
      />
      {layer.overlays?.map((overlay) => (
        <TileLayer
          key={`${layer.id}-${overlay.id}`}
          url={leafletTileUrl(overlay)}
          attribution={overlay.attribution}
          maxNativeZoom={overlay.maxNativeZoom}
          maxZoom={19}
          zIndex={2}
        />
      ))}

      {/* While picking a Street View spot the boundaries stop catching clicks. */}
      <GeoJSON
        key={picking ? 'picking' : 'browsing'}
        data={DISTRICT_GEOJSON}
        style={boundaryStyle}
        interactive={!picking}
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
            <Popup className="dineai-popup" minWidth={230} maxWidth={260} autoPanPaddingTopRight={popupPaddingTopRight()}>
              <RestaurantPopup restaurant={restaurant} onStreetView={onStreetView} />
            </Popup>
          </Marker>
        );
      })}

      <MapEvents picking={picking} onPick={onPick} onViewChange={onViewChange} />
    </MapContainer>
  );
}
