/*
 * Road routing for the Explore Map, using OSRM (Open Source Routing Machine) over OpenStreetMap
 * roads, the same map data as the base tiles. Every road distance, travel time and route line
 * comes from the routing server; nothing here estimates them from coordinates.
 *
 * By default this uses the public OSRM demo server, which is free and keyless but fair-use only
 * (about one request per second, no heavy traffic). For production, run your own OSRM and point
 * VITE_ROUTING_URL at it.
 */
import { isValidCoordinate } from './geo';

const ROUTING_URL = (import.meta.env.VITE_ROUTING_URL || 'https://router.project-osrm.org').replace(/\/+$/, '');
const PROFILE = 'driving';
const TIMEOUT_MS = 15_000;
/** A point farther than this from any mapped road is treated as unroutable instead of silently snapped. */
const MAX_SNAP_M = 1500;
/** Table requests are split so each one stays well inside the server's size limit. */
const TABLE_CHUNK = 90;

export const ROUTING_ATTRIBUTION = 'Routing &copy; <a href="https://project-osrm.org" target="_blank" rel="noreferrer">OSRM</a>';

export const ROUTING_MESSAGES = {
  unavailable: 'The road routing service can’t be reached right now, so the road route and travel time aren’t available. Check your connection and try again.',
  busy: 'The road routing service is busy right now. Please try again in a moment.',
  'no-route': 'No road route could be found between your location and this restaurant.',
  'origin-off-road': 'There’s no mapped road near your current location, so a road route can’t be calculated.',
  'destination-off-road': 'There’s no mapped road near this restaurant’s registered location, so a road route can’t be calculated.',
  'invalid-origin': 'Your current location isn’t valid, so a road route can’t be calculated. Try refreshing your location.',
  'invalid-destination': 'This restaurant’s registered location is missing or invalid, so a road route can’t be calculated.',
};

export class RoutingError extends Error {
  constructor(kind) {
    super(ROUTING_MESSAGES[kind] ?? ROUTING_MESSAGES.unavailable);
    this.name = 'RoutingError';
    this.kind = kind in ROUTING_MESSAGES ? kind : 'unavailable';
  }
}

/** The error kind for anything thrown by this module (network failures count as "unavailable"). */
export const routingErrorKind = (error) => (error instanceof RoutingError ? error.kind : 'unavailable');

/** OSRM takes "longitude,latitude"; six decimals is about 10 cm. */
const lngLat = ({ latitude, longitude }) => `${longitude.toFixed(6)},${latitude.toFixed(6)}`;

async function requestOsrm(service, points, params, signal) {
  const url = `${ROUTING_URL}/${service}/v1/${PROFILE}/${points.map(lngLat).join(';')}?${new URLSearchParams(params)}`;
  const timeout = AbortSignal.timeout(TIMEOUT_MS);

  let response;
  try {
    response = await fetch(url, { signal: signal ? AbortSignal.any([signal, timeout]) : timeout });
  } catch (error) {
    if (signal?.aborted) throw error; // Cancelled by the caller, not a service problem.
    throw new RoutingError('unavailable');
  }

  if (response.status === 429) throw new RoutingError('busy');

  let body = null;
  try {
    body = await response.json();
  } catch {
    // Handled below: a non-JSON reply means the service isn't working.
  }
  if (body?.code === 'Ok') return body;
  if (body?.code === 'NoRoute' || body?.code === 'NoSegment' || body?.code === 'InvalidValue') throw new RoutingError('no-route');
  throw new RoutingError('unavailable');
}

function assertPoints(from, to) {
  if (!isValidCoordinate(from)) throw new RoutingError('invalid-origin');
  if (!isValidCoordinate(to)) throw new RoutingError('invalid-destination');
}

/**
 * The driving route along roads from `from` to `to` (both `{ latitude, longitude }`).
 *
 * Resolves to `{ distance, duration, path, originGap, destinationGap }`: road distance in metres,
 * travel time in seconds, the route line as `[lat, lng]` pairs, and how far each point is from
 * the road where the route actually starts or ends (in metres). Rejects with a `RoutingError`.
 */
export async function fetchRoadRoute(from, to, { signal } = {}) {
  assertPoints(from, to);
  const body = await requestOsrm('route', [from, to], { overview: 'full', geometries: 'geojson', alternatives: 'false', steps: 'false' }, signal);

  const [start, end] = body.waypoints ?? [];
  if (start?.distance > MAX_SNAP_M) throw new RoutingError('origin-off-road');
  if (end?.distance > MAX_SNAP_M) throw new RoutingError('destination-off-road');

  const route = body.routes?.[0];
  const coordinates = route?.geometry?.coordinates;
  if (!route || !Number.isFinite(route.distance) || !Number.isFinite(route.duration) || !coordinates?.length) throw new RoutingError('no-route');

  return {
    distance: route.distance,
    duration: route.duration,
    path: coordinates.map(([longitude, latitude]) => [latitude, longitude]),
    originGap: start?.distance ?? 0,
    destinationGap: end?.distance ?? 0,
  };
}

/**
 * Road distance and travel time from `from` to many destinations (`[{ id, point }]`), as a Map of
 * id → `{ distance, duration }`. Destinations with no road route, or far from any road, are left out.
 */
export async function fetchRoadDistances(from, destinations, { signal } = {}) {
  if (!isValidCoordinate(from)) throw new RoutingError('invalid-origin');
  const valid = destinations.filter(({ point }) => isValidCoordinate(point));
  const results = new Map();

  // One request at a time keeps within the public server's fair-use rate.
  for (let index = 0; index < valid.length; index += TABLE_CHUNK) {
    const chunk = valid.slice(index, index + TABLE_CHUNK);
    const body = await requestOsrm('table', [from, ...chunk.map(({ point }) => point)], { sources: '0', annotations: 'distance,duration' }, signal);
    if (body.sources?.[0]?.distance > MAX_SNAP_M) throw new RoutingError('origin-off-road');

    chunk.forEach(({ id }, position) => {
      const distance = body.distances?.[0]?.[position + 1];
      const duration = body.durations?.[0]?.[position + 1];
      const snap = body.destinations?.[position + 1]?.distance;
      if (Number.isFinite(distance) && Number.isFinite(duration) && !(snap > MAX_SNAP_M)) results.set(id, { distance, duration });
    });
  }

  return results;
}
