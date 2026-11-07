import { useCallback, useEffect, useMemo, useState } from 'react';
import { restaurantCoordinate, straightLineDistanceMeters } from '../lib/geo';
import { fetchRoadDistances, fetchRoadRoute, ROUTING_MESSAGES, routingErrorKind } from '../lib/routing';

/** Re-route the selected restaurant once the customer has moved this far from where the route starts. */
const ROUTE_REFRESH_M = 75;
/** The list's road distances are less precise, so they're recalculated less often. */
const DISTANCES_REFRESH_M = 300;

const EMPTY = new Map();

const pointKey = (point) => `${point.latitude.toFixed(6)},${point.longitude.toFixed(6)}`;

/**
 * The customer's position, held still until they move more than `thresholdM` from it or
 * `refreshKey` changes (a manual location refresh), so live GPS updates don't re-request routes
 * every few seconds.
 */
function useAnchoredOrigin(position, thresholdM, refreshKey) {
  const [anchor, setAnchor] = useState(null);
  let next = anchor;
  if (!position) {
    next = null;
  } else if (!anchor || anchor.refreshKey !== refreshKey || straightLineDistanceMeters(anchor, position) > thresholdM) {
    next = { latitude: position.latitude, longitude: position.longitude, refreshKey };
  }
  if (next !== anchor) setAnchor(next);
  return next;
}

/**
 * The road route from the customer to the selected restaurant, from the routing service.
 *
 * `status`: idle (nothing selected) | needs-location | loading | ready | error.
 * `route`: `{ distance, duration, path, originGap, destinationGap }` (see `fetchRoadRoute`), kept
 * on screen while the same restaurant is being re-routed. `restaurantId` is the restaurant `route`
 * leads to. `message` explains an error; `retry()` asks again.
 */
export function useRoadRoute(position, restaurant, refreshKey) {
  const origin = useAnchoredOrigin(position, ROUTE_REFRESH_M, refreshKey);
  const restaurantId = restaurant?.id ?? null;
  const latitude = restaurant?.latitude;
  const longitude = restaurant?.longitude;
  const destination = useMemo(() => restaurantCoordinate({ latitude, longitude }), [latitude, longitude]);
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState({ key: null, restaurantId: null, route: null, errorKind: null });
  const retry = useCallback(() => setAttempt((count) => count + 1), []);

  const requestKey = restaurantId != null && origin && destination ? `${restaurantId}|${pointKey(origin)}|${pointKey(destination)}|${attempt}` : null;

  useEffect(() => {
    if (!requestKey) return undefined;
    const controller = new AbortController();
    fetchRoadRoute(origin, destination, { signal: controller.signal })
      .then((route) => setResult({ key: requestKey, restaurantId, route, errorKind: null }))
      .catch((error) => {
        if (!controller.signal.aborted) setResult({ key: requestKey, restaurantId, route: null, errorKind: routingErrorKind(error) });
      });
    return () => controller.abort();
  }, [requestKey, restaurantId, origin, destination]);

  const base = { restaurantId, route: null, errorKind: null, message: null, retry };
  if (restaurantId == null) return { ...base, status: 'idle' };
  if (!destination) return { ...base, status: 'error', errorKind: 'invalid-destination', message: ROUTING_MESSAGES['invalid-destination'] };
  if (!origin) return { ...base, status: 'needs-location' };

  if (result.key !== requestKey) {
    return { ...base, status: 'loading', route: result.restaurantId === restaurantId ? result.route : null };
  }
  if (result.errorKind) return { ...base, status: 'error', errorKind: result.errorKind, message: ROUTING_MESSAGES[result.errorKind] };
  return { ...base, status: 'ready', route: result.route };
}

/**
 * Road distance and travel time from the customer to each restaurant (for the results list),
 * from the routing service's table endpoint.
 *
 * `distances` maps restaurant id → `{ distance, duration }`; restaurants without a road route
 * are missing from it. `status`: idle | loading | ready | error.
 */
export function useRoadDistances(position, restaurants, refreshKey) {
  const origin = useAnchoredOrigin(position, DISTANCES_REFRESH_M, refreshKey);
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState({ key: null, originKey: null, distances: EMPTY, errorKind: null });
  const retry = useCallback(() => setAttempt((count) => count + 1), []);

  const destinations = useMemo(
    () => restaurants.map((restaurant) => ({ id: restaurant.id, point: restaurantCoordinate(restaurant) })).filter(({ point }) => point),
    [restaurants],
  );
  const originKey = origin ? pointKey(origin) : null;
  const destinationsKey = destinations.map(({ id, point }) => `${id}:${pointKey(point)}`).join(';');
  const requestKey = originKey && destinations.length ? `${originKey}|${destinationsKey}|${attempt}` : null;

  useEffect(() => {
    if (!requestKey) return undefined;
    const controller = new AbortController();
    fetchRoadDistances(origin, destinations, { signal: controller.signal })
      .then((distances) => setResult({ key: requestKey, originKey, distances, errorKind: null }))
      .catch((error) => {
        if (!controller.signal.aborted) setResult({ key: requestKey, originKey, distances: EMPTY, errorKind: routingErrorKind(error) });
      });
    return () => controller.abort();
  }, [requestKey, originKey, origin, destinations]);

  const base = { distances: EMPTY, errorKind: null, message: null, retry };
  if (!origin) return { ...base, status: 'idle' };
  if (!requestKey) return { ...base, status: 'ready' };
  // While a new filter's results load from the same starting point, the known distances stay.
  if (result.key !== requestKey) return { ...base, status: 'loading', distances: result.originKey === originKey ? result.distances : EMPTY };
  if (result.errorKind) return { ...base, status: 'error', errorKind: result.errorKind, message: ROUTING_MESSAGES[result.errorKind] };
  return { ...base, status: 'ready', distances: result.distances };
}
