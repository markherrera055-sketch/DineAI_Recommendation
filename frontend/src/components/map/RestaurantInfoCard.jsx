import { useEffect } from 'react';
import { Link } from 'react-router';
import { cn } from '../../lib/cn';
import { formatDistance, formatDuration } from '../../lib/geo';
import { formatPriceRange, restaurantTags } from '../../lib/restaurants';
import { ArrowRightIcon, LocateIcon, MapPinIcon, XIcon } from '../ui/Icons';
import { Spinner } from '../ui/PageStates';

/** Route ends farther than this from the pin get a note that the last stretch isn't on a mapped road. */
const NOTABLE_GAP_M = 50;

/**
 * The road distance and travel time from the customer to the restaurant (from the routing
 * service), the state of that calculation, or a prompt to share their location.
 */
function RouteNote({ route, locationStatus, onLocate, className }) {
  // While the same restaurant is re-routed (the customer moved), the previous figures stay visible.
  const roadRoute = route?.status === 'ready' || route?.status === 'loading' ? route.route : null;

  if (roadRoute) {
    return (
      <div className={className} aria-busy={route.status === 'loading'}>
        {route.status === 'loading' && <p className="float-right text-[11px] font-medium text-muted">Updating…</p>}
        <dl className="flex flex-wrap gap-x-5 gap-y-1">
          <div>
            <dt className="text-[11px] font-semibold tracking-wide text-muted uppercase">Road distance</dt>
            <dd className="text-[15px] font-bold text-ink">{formatDistance(roadRoute.distance)}</dd>
          </div>
          <div>
            <dt className="text-[11px] font-semibold tracking-wide text-muted uppercase">Est. travel time</dt>
            <dd className="text-[15px] font-bold text-ink">{formatDuration(roadRoute.duration)}</dd>
          </div>
        </dl>
        <p className="mt-1 text-[12px] leading-snug text-muted">
          Driving route along roads from your current location.
          {roadRoute.destinationGap > NOTABLE_GAP_M && <> The route ends at the nearest mapped road, about {formatDistance(roadRoute.destinationGap)} from the restaurant’s pin.</>}
        </p>
      </div>
    );
  }

  if (route?.status === 'error') {
    return (
      <div className={className} role="alert">
        <p className="text-[13px] leading-snug text-danger">{route.message}</p>
        {route.errorKind !== 'invalid-destination' && (
          <button type="button" onClick={route.retry} className="mt-1 text-[13px] font-semibold text-gps-deep hover:underline">
            Try again
          </button>
        )}
      </div>
    );
  }

  if (route?.status === 'loading') {
    return (
      <div className={className}>
        <Spinner label="Calculating the road route…" />
      </div>
    );
  }

  if (locationStatus === 'locating') {
    return (
      <div className={className}>
        <Spinner label="Finding your location…" />
      </div>
    );
  }

  if (!onLocate) return null;

  return (
    <div className={className}>
      <button type="button" onClick={onLocate} className="inline-flex items-center gap-1.5 text-[13px] font-semibold text-gps-deep hover:underline">
        <LocateIcon size={14} />
        Use My Current Location
      </button>
      <p className="mt-0.5 text-[12px] leading-snug text-muted">to see the road route, distance and travel time to this restaurant.</p>
    </div>
  );
}

/**
 * Details of the selected restaurant, docked to the bottom of the map: name, address, and the
 * road distance and travel time from the customer. The map frames both markers in the space above it,
 * so the card never hides the customer or the restaurant.
 */
export default function RestaurantInfoCard({ restaurant, route, locationStatus, onLocate, onClose, ref, className, style }) {
  const tags = restaurantTags(restaurant);
  const priceRange = formatPriceRange(restaurant.price_range);
  const headingId = `map-restaurant-${restaurant.id}`;

  useEffect(() => {
    const closeOnEscape = (event) => event.key === 'Escape' && onClose();
    document.addEventListener('keydown', closeOnEscape);
    return () => document.removeEventListener('keydown', closeOnEscape);
  }, [onClose]);

  return (
    <section
      ref={ref}
      aria-labelledby={headingId}
      style={style}
      className={cn('pointer-events-auto rounded-2xl bg-white p-4 text-ink shadow-xl shadow-ink/20 ring-1 ring-line', className)}
    >
      <div className="flex items-start gap-3">
        <span className="mt-0.5 shrink-0" aria-hidden="true">
          <svg viewBox="0 0 28 36" width="20" height="26">
            <path d="M14 35s12-11.3 12-20.5a12 12 0 0 0-24 0C2 23.7 14 35 14 35z" fill="var(--color-tangerine)" stroke="#fff" strokeWidth="2" />
            <circle cx="14" cy="14" r="4" fill="#fff" />
          </svg>
        </span>
        <div className="min-w-0 flex-1">
          <p className="text-[11px] font-semibold tracking-wide text-tangerine uppercase">{restaurant.municipality_label}</p>
          <h3 id={headingId} className="text-base leading-snug font-bold">
            {restaurant.name}
          </h3>
          {(tags.length > 0 || priceRange) && <p className="mt-0.5 line-clamp-1 text-[13px] text-muted">{[...tags, priceRange].filter(Boolean).join(' • ')}</p>}
        </div>
        <button
          type="button"
          onClick={onClose}
          aria-label="Close restaurant details"
          title="Close"
          className="-mt-1 -mr-1 shrink-0 rounded-lg p-1.5 text-muted transition-colors hover:bg-canvas hover:text-ink"
        >
          <XIcon size={16} />
        </button>
      </div>

      <p className="mt-2.5 flex gap-1.5 text-[13px] text-ink">
        <MapPinIcon size={14} className="mt-0.5 shrink-0 text-forest" />
        <span>
          <span className="sr-only">Address: </span>
          {restaurant.address || `${restaurant.municipality_label}, Oriental Mindoro`}
          {!restaurant.address && <span className="text-muted"> · street address not listed yet</span>}
        </span>
      </p>

      <div className="mt-3 flex flex-wrap items-end justify-between gap-x-4 gap-y-2.5">
        <RouteNote route={route} locationStatus={locationStatus} onLocate={onLocate} className="min-w-0 flex-1 basis-56 rounded-lg bg-gps-soft px-3 py-2" />
        <Link
          to={`/restaurants/${restaurant.id}`}
          state={{ source: 'map' }}
          className="inline-flex shrink-0 items-center gap-1 text-[13px] font-semibold text-forest hover:underline tap-target"
        >
          View details <ArrowRightIcon size={13} />
        </Link>
      </div>
    </section>
  );
}
