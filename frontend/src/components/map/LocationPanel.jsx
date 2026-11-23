import { latLngBounds } from 'leaflet';
import { DISTRICT_BOUNDS } from '../../lib/district';
import { formatAccuracy, formatCoordinate, formatDistance, formatDuration, restaurantCoordinate } from '../../lib/geo';
import Button from '../ui/Button';
import Card from '../ui/Card';
import { LocateIcon, ResetIcon, XIcon } from '../ui/Icons';
import { Spinner } from '../ui/PageStates';

const DISTRICT = latLngBounds(DISTRICT_BOUNDS);
/** Fixes less precise than this are usually Wi-Fi or IP based rather than GPS. */
const LOW_ACCURACY_M = 500;

function Row({ label, children }) {
  return (
    <div className="flex gap-3 py-2">
      <dt className="w-[86px] shrink-0 text-[12px] font-semibold tracking-wide text-muted uppercase">{label}</dt>
      <dd className="min-w-0 flex-1 text-[13px] text-ink">{children}</dd>
    </div>
  );
}

/** Road distance and travel time for the selected restaurant, or why they aren't available. */
function RouteRows({ selectedRestaurant, route }) {
  if (!selectedRestaurant) {
    return (
      <Row label="Route">
        <span className="text-muted">Select a restaurant on the map or in the list to see the road route.</span>
      </Row>
    );
  }

  if (route.status === 'error') {
    return (
      <Row label="Route">
        <span role="alert" className="block text-danger">
          {route.message}
        </span>
        {route.errorKind !== 'invalid-destination' && (
          <button type="button" onClick={route.retry} className="mt-1 text-[13px] font-semibold text-gps-deep hover:underline">
            Try again
          </button>
        )}
      </Row>
    );
  }

  if (!route.route) {
    return (
      <Row label="Route">
        <Spinner label="Calculating the road route…" />
      </Row>
    );
  }

  const updating = route.status === 'loading';
  return (
    <>
      <Row label="Road distance">
        <span className="text-base font-bold text-gps-deep">{formatDistance(route.route.distance)}</span>
        {updating && <span className="ml-2 text-[12px] text-muted">Updating…</span>}
      </Row>
      <Row label="Travel time">
        <span className="text-base font-bold text-gps-deep">{formatDuration(route.route.duration)}</span>
        <span className="mt-0.5 block text-[12px] text-muted">Estimated driving time along roads.</span>
      </Row>
    </>
  );
}

/**
 * "Your location" card on the Explore Map: asks for GPS on request, explains any problem, and
 * shows the road route summary (distance and travel time from the routing service) to the
 * selected restaurant.
 */
export default function LocationPanel({ location, selectedRestaurant, route, bordered = true, className }) {
  const { status, position, message, permission, locate, refresh, refreshing, refreshMessage, stop } = location;
  const destination = restaurantCoordinate(selectedRestaurant);
  const blockedUpFront = status === 'idle' && permission === 'denied';
  const canRetry = status === 'error';
  const outsideDistrict = position && !DISTRICT.contains([position.latitude, position.longitude]);

  return (
    <Card as="section" aria-labelledby="your-location-heading" bordered={bordered} className={className}>
      <div className="flex items-center justify-between gap-3">
        <div className="flex items-center gap-2">
          <LocateIcon size={18} className="text-gps" />
          <h2 id="your-location-heading" className="text-lg font-bold tracking-tight">
            Your location
          </h2>
          {position && (
            <span className="inline-flex items-center gap-1.5 rounded-full bg-gps-soft px-2 py-0.5 text-[11px] font-semibold text-gps-deep">
              <span className="size-1.5 rounded-full bg-gps" aria-hidden="true" />
              Live
            </span>
          )}
        </div>
        {position && (
          <div className="flex items-center gap-1">
            <Button variant="ghost" size="sm" onClick={refresh} disabled={refreshing} title="Get a fresh GPS fix">
              <ResetIcon size={14} className={refreshing ? 'animate-spin' : undefined} />
              {refreshing ? 'Refreshing…' : 'Refresh'}
            </Button>
            <Button variant="ghost" size="sm" onClick={stop}>
              <XIcon size={14} />
              Stop
            </Button>
          </div>
        )}
      </div>

      <div aria-live="polite">
        {!position && (
          <>
            <p className="mt-3 text-[13px] text-muted">
              See the road route, distance and travel time to each restaurant. Your browser will ask for permission first. Your location isn’t saved or sent to DineAI’s server; it’s only shared with the OSRM routing service to calculate routes.
            </p>

            {(blockedUpFront || message) && (
              <p role="alert" className="mt-3 rounded-lg bg-danger-soft px-3.5 py-3 text-[13px] text-danger">
                {message ?? 'Location access is blocked for this site. Allow location in your browser’s settings, then try again.'}
              </p>
            )}

            {status !== 'unsupported' && status !== 'insecure' && (
              <Button onClick={locate} disabled={status === 'locating'} block className="mt-4">
                {status === 'locating' ? (
                  <>
                    <span className="size-4 animate-spin rounded-full border-2 border-white/40 border-t-white" aria-hidden="true" />
                    Finding your location…
                  </>
                ) : (
                  <>
                    <LocateIcon size={16} />
                    {canRetry || blockedUpFront ? 'Try again' : 'Use My Current Location'}
                  </>
                )}
              </Button>
            )}
          </>
        )}

        {position && (
          <>
            <dl className="mt-3 divide-y divide-line border-y border-line">
              <Row label="You">
                <span className="flex items-center gap-2">
                  <span className="size-2.5 shrink-0 rounded-full bg-gps ring-2 ring-gps/25" aria-hidden="true" />
                  <span className="tabular-nums">{formatCoordinate(position)}</span>
                </span>
                {Number.isFinite(position.accuracy) && <span className="mt-0.5 block text-[12px] text-muted">Accuracy {formatAccuracy(position.accuracy)}</span>}
              </Row>
              <Row label="Restaurant">
                {selectedRestaurant ? (
                  <>
                    <span className="font-semibold">{selectedRestaurant.name}</span>
                    <span className="mt-0.5 block text-[12px] text-muted">
                      {selectedRestaurant.address || selectedRestaurant.municipality_label}
                      {destination && <span className="block tabular-nums">{formatCoordinate(destination)}</span>}
                    </span>
                  </>
                ) : (
                  <span className="text-muted">None selected</span>
                )}
              </Row>
              <RouteRows selectedRestaurant={selectedRestaurant} route={route} />
            </dl>

            {refreshMessage && (
              <p role="status" className="mt-3 rounded-lg bg-mango/30 px-3.5 py-2.5 text-[12px] text-ink">
                {refreshMessage}
              </p>
            )}

            {position.accuracy > LOW_ACCURACY_M && (
              <p className="mt-3 rounded-lg bg-mango/30 px-3.5 py-2.5 text-[12px] text-ink">
                Your location is approximate ({formatAccuracy(position.accuracy)}), so the route’s starting point may be off. Turning on your device’s GPS gives a more precise position.
              </p>
            )}
            {outsideDistrict && (
              <p className="mt-3 rounded-lg bg-mint px-3.5 py-2.5 text-[12px] text-forest">
                You’re outside Oriental Mindoro’s 2nd District, so these restaurants may be far from you.
              </p>
            )}
          </>
        )}
      </div>
    </Card>
  );
}
