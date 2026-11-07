/*
 * Geometry and formatting helpers for the maps.
 *
 * `straightLineDistanceMeters` is a straight-line ("as the crow flies") Haversine distance. It is
 * only used internally (ignoring GPS jitter, deciding when to re-route, framing the map) and is
 * never shown to customers as a distance: road distances and travel times come from the routing
 * service in `routing.js`.
 */

const EARTH_RADIUS_M = 6_371_000;

const toRadians = (degrees) => (degrees * Math.PI) / 180;

/** True for a finite latitude/longitude pair within the valid ranges. */
export function isValidCoordinate(point) {
  if (!point) return false;
  const { latitude, longitude } = point;
  return Number.isFinite(latitude) && Number.isFinite(longitude) && Math.abs(latitude) <= 90 && Math.abs(longitude) <= 180;
}

/** Coordinates of a restaurant record as numbers, or null when they're missing or invalid. */
export function restaurantCoordinate(restaurant) {
  if (!restaurant || restaurant.latitude == null || restaurant.longitude == null) return null;
  const point = { latitude: Number(restaurant.latitude), longitude: Number(restaurant.longitude) };
  return isValidCoordinate(point) ? point : null;
}

/** Straight-line (Haversine) distance in metres between two `{ latitude, longitude }` points, or null if either is invalid. */
export function straightLineDistanceMeters(from, to) {
  if (!isValidCoordinate(from) || !isValidCoordinate(to)) return null;

  const latitudeDelta = toRadians(to.latitude - from.latitude);
  const longitudeDelta = toRadians(to.longitude - from.longitude);
  const a =
    Math.sin(latitudeDelta / 2) ** 2 + Math.cos(toRadians(from.latitude)) * Math.cos(toRadians(to.latitude)) * Math.sin(longitudeDelta / 2) ** 2;

  return EARTH_RADIUS_M * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
}

/**
 * "450 m" under a kilometre (to the nearest 10 m), "2.4 km" under 10 km, "15 km" beyond.
 * Returns null for a missing distance.
 */
export function formatDistance(meters) {
  if (meters == null || !Number.isFinite(meters) || meters < 0) return null;
  if (meters < 10) return 'under 10 m';
  const roundedMeters = Math.round(meters / 10) * 10;
  if (roundedMeters < 1000) return `${roundedMeters} m`;
  const kilometres = meters / 1000;
  if (kilometres < 9.95) return `${kilometres.toFixed(1)} km`;
  return `${Math.round(kilometres).toLocaleString('en-PH')} km`;
}

/** "12.96746, 121.47754" — five decimals is about 1 m, finer than consumer GPS. */
export function formatCoordinate({ latitude, longitude }) {
  return `${latitude.toFixed(5)}, ${longitude.toFixed(5)}`;
}

/** "±8 m" / "±1.2 km" for a GPS accuracy radius in metres. */
export function formatAccuracy(meters) {
  if (!Number.isFinite(meters) || meters < 0) return null;
  return meters < 10 ? `±${Math.max(1, Math.round(meters))} m` : `±${formatDistance(meters)}`;
}

/** "under 1 min", "12 min", "1 hr 5 min" for a travel time in seconds. Returns null for a missing time. */
export function formatDuration(seconds) {
  if (seconds == null || !Number.isFinite(seconds) || seconds < 0) return null;
  const minutes = Math.round(seconds / 60);
  if (minutes < 1) return 'under 1 min';
  if (minutes < 60) return `${minutes} min`;
  const hours = Math.floor(minutes / 60);
  const rest = minutes % 60;
  return rest ? `${hours} hr ${rest} min` : `${hours} hr`;
}
