import { useCallback, useEffect, useEffectEvent, useImperativeHandle, useRef, useState } from 'react';
import { latLngBounds } from 'leaflet';
import { Circle, GeoJSON, MapContainer, Marker, Pane, Polyline, TileLayer, Tooltip, useMapEvents } from 'react-leaflet';
import { BOUNDARY_ATTRIBUTION, DISTRICT_BOUNDS, DISTRICT_GEOJSON, MAX_BOUNDS, MUNICIPALITIES, MUNICIPALITY_BOUNDS } from '../../lib/district';
import { formatDistance, formatDuration, restaurantCoordinate, straightLineDistanceMeters } from '../../lib/geo';
import { boundaryColors, mapTypeById } from '../../lib/mapLayers';
import { ROUTING_ATTRIBUTION } from '../../lib/routing';
import { CUSTOMER_ICON, municipalityLabelIcon, RESTAURANT_ICON, SELECTED_RESTAURANT_ICON } from './markers';

const FLY_DURATION = 0.7;
const FIT_OPTIONS = { padding: [28, 28], duration: FLY_DURATION };
const FOCUS_ZOOM = 16;
const MAX_FIT_ZOOM = 17;
const USER_ZOOM = 15;
/** Only frame the customer together with their nearest restaurant when it's reasonably close. */
const NEAREST_FRAME_LIMIT_M = 30_000;
/** Accuracy circles bigger than this (e.g. Wi-Fi/IP-based fixes) would just cover the map. */
const MAX_ACCURACY_CIRCLE_M = 3000;

/**
 * The road route: one thin, slightly transparent red line (matches `--color-route` in index.css)
 * with no casing, so street names, intersections and map details stay readable underneath.
 * Round joins keep the line smooth through every turn of the road geometry.
 */
const ROUTE_STYLE = { color: '#E53935', weight: 4, opacity: 0.88, lineCap: 'round', lineJoin: 'round' };
/** While the route is being recalculated the previous line stays, faded. */
const STALE_ROUTE_OPACITY = 0.45;
const ACCURACY_STYLE = { color: '#2563eb', weight: 1, opacity: 0.35, fillColor: '#2563eb', fillOpacity: 0.08 };

/**
 * Padding that keeps framed points clear of what floats over the map: the search bar and chips
 * at the top, the side panel on the left, and whatever is docked at the bottom (`insets` from
 * the parent, in pixels).
 */
function framePadding(map, insets) {
  const { x: width, y: height } = map.getSize();
  const wide = window.matchMedia('(min-width: 640px)').matches;
  const side = wide ? 64 : 36;
  const left = side + Math.min(insets.left ?? 0, Math.max(width - 2 * side - 160, 0));
  const top = insets.top ?? (wide ? 56 : 48);
  const bottom = Math.min(insets.bottom ?? 48, height - top - 80);
  return { paddingTopLeft: [left, top], paddingBottomRight: [side, bottom] };
}

/** Clicking empty map closes the selected restaurant's card. */
function MapClicks({ onClick }) {
  useMapEvents({ click: onClick });
  return null;
}

/**
 * The Leaflet map behind the Explore Map: base tiles, municipal boundaries and labels,
 * restaurant pins, and — once the customer shares it — their GPS position with the road route
 * to the selected restaurant.
 *
 * Any selection (from a pin or the list) focuses the map: with a known customer location the
 * view fits both markers above the docked info card, otherwise it centres on the restaurant.
 * When the road route arrives (and again after a manual location refresh), the view fits the
 * whole route. `route` is the result of `useRoadRoute()`; `refreshCount` comes from
 * `useGeolocation()`. `getInsets()` reports how much of the map's top, left and bottom is covered.
 */
export default function DistrictLeafletMap({
  ref,
  restaurants: allRestaurants,
  municipality,
  selection,
  mapType,
  userLocation,
  route,
  refreshCount,
  getInsets,
  onSelectRestaurant,
  onClearSelection,
  onSelectMunicipality,
}) {
  const [map, setMap] = useState(null);
  const fittedRef = useRef(null);
  const hadUserRef = useRef(false);
  const routeFitRef = useRef(null);
  const layer = mapTypeById(mapType);
  // A record with missing or invalid coordinates stays in the list but gets no pin.
  const restaurants = allRestaurants.filter((restaurant) => restaurantCoordinate(restaurant));

  const userPoint = userLocation ? [userLocation.latitude, userLocation.longitude] : null;
  const hasUser = Boolean(userPoint);
  const selectedRestaurant = restaurants.find((restaurant) => restaurant.id === selection?.id) ?? null;
  const selectedPoint = selectedRestaurant ? [selectedRestaurant.latitude, selectedRestaurant.longitude] : null;
  // Only a route that leads to the selected restaurant is drawn; there's no straight-line fallback.
  const roadRoute = userPoint && selectedRestaurant && route?.route && route.restaurantId === selectedRestaurant.id ? route.route : null;
  const routeIsStale = route?.status === 'loading';
  // Settled routes only, so a refresh fits the new route rather than the faded previous one.
  const routeFitKey = roadRoute && !routeIsStale ? `${selectedRestaurant.id}:${refreshCount}` : null;

  const boundaryStyle = useCallback(
    (feature) => {
      const active = feature.properties.slug === municipality;
      const colors = boundaryColors({ active, dimmed: Boolean(municipality) && !active, imagery: layer.imagery });
      return { color: colors.line, weight: colors.lineWidth, opacity: colors.lineOpacity, fillColor: colors.fill, fillOpacity: colors.fillOpacity };
    },
    [municipality, layer.imagery],
  );

  /** Fit the customer and the selected restaurant together, or centre on the restaurant alone. */
  const frameSelection = useEffectEvent(() => {
    if (!map || !selectedPoint) return;
    const points = userPoint ? [userPoint, selectedPoint] : [selectedPoint];
    const maxZoom = userPoint ? MAX_FIT_ZOOM : Math.max(map.getZoom(), FOCUS_ZOOM);
    map.flyToBounds(latLngBounds(points), { ...framePadding(map, getInsets()), maxZoom, duration: FLY_DURATION });
  });

  /** First GPS fix without a selection: show the customer with their nearest restaurant for context. */
  const frameUser = useEffectEvent(() => {
    if (!map || !userPoint) return;
    // Straight-line distance is fine for choosing what to frame; it's never shown.
    let nearest = null;
    for (const restaurant of restaurants) {
      const distance = straightLineDistanceMeters(userLocation, restaurantCoordinate(restaurant));
      if (distance != null && distance <= NEAREST_FRAME_LIMIT_M && (!nearest || distance < nearest.distance)) nearest = { restaurant, distance };
    }

    if (nearest) {
      const bounds = latLngBounds([userPoint, [nearest.restaurant.latitude, nearest.restaurant.longitude]]);
      map.flyToBounds(bounds, { ...framePadding(map, getInsets()), maxZoom: MAX_FIT_ZOOM, duration: FLY_DURATION });
    } else {
      map.flyTo(userPoint, Math.max(map.getZoom(), USER_ZOOM), { duration: FLY_DURATION });
    }
  });

  /** Fit the whole road route, plus both markers, above the docked info card. */
  const frameRoute = useEffectEvent(() => {
    if (!map || !roadRoute) return;
    const bounds = latLngBounds(roadRoute.path).extend(userPoint).extend(selectedPoint);
    map.flyToBounds(bounds, { ...framePadding(map, getInsets()), maxZoom: MAX_FIT_ZOOM, duration: FLY_DURATION });
  });

  useImperativeHandle(ref, () => ({
    showDistrict: () => map?.flyToBounds(DISTRICT_BOUNDS, { ...framePadding(map, getInsets()), duration: FLY_DURATION }),
    zoomIn: () => map?.zoomIn(),
    zoomOut: () => map?.zoomOut(),
    showUser: () => userPoint && map?.flyTo(userPoint, Math.max(map.getZoom(), USER_ZOOM), { duration: FLY_DURATION }),
  }));

  // Frame the chosen municipality, or the whole district for "All municipalities".
  useEffect(() => {
    if (!map || fittedRef.current === municipality) return;
    fittedRef.current = municipality;
    map.flyToBounds(MUNICIPALITY_BOUNDS[municipality] ?? DISTRICT_BOUNDS, { ...framePadding(map, getInsets()), duration: FLY_DURATION });
  }, [map, municipality, getInsets]);

  // Focus a newly selected restaurant, and re-frame when the customer's location first arrives.
  useEffect(() => {
    if (!map) return;
    const userJustArrived = hasUser && !hadUserRef.current;
    hadUserRef.current = hasUser;

    // A new selection gets its route framed again once the route is known.
    routeFitRef.current = null;
    if (selection) frameSelection();
    else if (userJustArrived) frameUser();
  }, [map, selection, hasUser]);

  // Fit the route once per selection and per manual location refresh, not on every GPS update.
  useEffect(() => {
    if (!map || !routeFitKey || routeFitRef.current === routeFitKey) return;
    routeFitRef.current = routeFitKey;
    frameRoute();
  }, [map, selection, routeFitKey]);

  // A customer outside the district can still pan to their own marker.
  const outsideKey = userPoint && !MAX_BOUNDS.contains(userPoint) ? `${userPoint[0].toFixed(2)},${userPoint[1].toFixed(2)}` : null;
  useEffect(() => {
    if (!map) return;
    if (!outsideKey) {
      map.setMaxBounds(MAX_BOUNDS);
      return;
    }
    const [lat, lng] = outsideKey.split(',').map(Number);
    map.setMaxBounds(latLngBounds(MAX_BOUNDS.getSouthWest(), MAX_BOUNDS.getNorthEast()).extend([lat, lng]).pad(0.2));
  }, [map, outsideKey]);

  return (
    <MapContainer
      ref={setMap}
      bounds={DISTRICT_BOUNDS}
      boundsOptions={{ padding: FIT_OPTIONS.padding }}
      maxBounds={MAX_BOUNDS}
      minZoom={7}
      maxZoom={19}
      // Zoom buttons are drawn with the other map controls (DistrictMap).
      zoomControl={false}
      className="h-full w-full bg-mint"
    >
      {/* Keyed by map type so the attribution follows the tiles. */}
      <TileLayer key={layer.id} url={layer.url} className={layer.className} attribution={layer.attribution} maxNativeZoom={layer.maxNativeZoom} maxZoom={19} />
      {layer.overlays?.map((overlay) => (
        <TileLayer key={`${layer.id}-${overlay.id}`} url={overlay.url} attribution={overlay.attribution} maxNativeZoom={overlay.maxNativeZoom} maxZoom={19} zIndex={2} />
      ))}

      <GeoJSON
        data={DISTRICT_GEOJSON}
        style={boundaryStyle}
        attribution={BOUNDARY_ATTRIBUTION}
        eventHandlers={{ click: (event) => onSelectMunicipality(event.layer.feature.properties.slug) }}
      />

      {/* Labels sit above the boundaries but below the markers and let clicks through. */}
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

      {roadRoute && (
        <Polyline
          positions={roadRoute.path}
          pathOptions={{ ...ROUTE_STYLE, opacity: routeIsStale ? STALE_ROUTE_OPACITY : ROUTE_STYLE.opacity }}
          attribution={ROUTING_ATTRIBUTION}
          interactive={false}
        >
          {!routeIsStale && (
            <Tooltip permanent direction="center" className="dineai-distance-label" opacity={1}>
              {formatDistance(roadRoute.distance)} · {formatDuration(roadRoute.duration)}
            </Tooltip>
          )}
        </Polyline>
      )}

      {userPoint && userLocation.accuracy <= MAX_ACCURACY_CIRCLE_M && (
        <Circle center={userPoint} radius={userLocation.accuracy} pathOptions={ACCURACY_STYLE} interactive={false} />
      )}

      {userPoint && (
        <Marker position={userPoint} icon={CUSTOMER_ICON} zIndexOffset={500} title="Your current location" alt="Your current location" keyboard={false}>
          <Tooltip direction="top" className="dineai-map-tooltip">
            Your current location
          </Tooltip>
        </Marker>
      )}

      {restaurants.map((restaurant) => {
        const selected = selection?.id === restaurant.id;
        return (
          <Marker
            key={restaurant.id}
            position={[restaurant.latitude, restaurant.longitude]}
            icon={selected ? SELECTED_RESTAURANT_ICON : RESTAURANT_ICON}
            zIndexOffset={selected ? 1000 : 0}
            title={restaurant.name}
            alt={restaurant.name}
            eventHandlers={{ click: () => onSelectRestaurant(restaurant.id, 'map') }}
          />
        );
      })}

      <MapClicks onClick={onClearSelection} />
    </MapContainer>
  );
}
