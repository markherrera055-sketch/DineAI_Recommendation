import { Link } from 'react-router';
import { cn } from '../../lib/cn';
import { formatPriceRange, restaurantTags } from '../../lib/restaurants';
import { ArrowRightIcon, MapPinIcon } from '../ui/Icons';

/** A restaurant in the Explore Map results. Selecting it highlights its pin on the map. */
export default function RestaurantListItem({ restaurant, selected, onSelect, ref }) {
  const tags = restaurantTags(restaurant);
  const priceRange = formatPriceRange(restaurant.price_range);

  return (
    <li ref={ref}>
      <article
        className={cn(
          'rounded-xl border bg-white transition-colors',
          selected ? 'border-tangerine ring-2 ring-tangerine/30' : 'border-line hover:border-forest/30',
        )}
      >
        <button type="button" onClick={onSelect} aria-pressed={selected} className="block w-full px-4 pt-4 pb-2 text-left">
          <span className="flex items-start justify-between gap-3">
            <span className="text-[15px] leading-snug font-bold text-ink">{restaurant.name}</span>
            {priceRange && <span className="shrink-0 text-[13px] font-semibold text-forest">{priceRange}</span>}
          </span>
          <span className="mt-1 block text-[13px] text-muted">{[restaurant.municipality_label, ...tags].join(' • ')}</span>
          {restaurant.address && (
            <span className="mt-2 flex gap-1.5 text-[13px] text-ink">
              <MapPinIcon size={14} className="mt-0.5 shrink-0 text-forest" />
              {restaurant.address}
            </span>
          )}
        </button>
        <div className="flex items-center justify-between px-4 pb-3.5">
          <span className="text-[12px] font-medium text-tangerine">{selected ? 'Shown on map' : 'Tap to show on map'}</span>
          <Link to={`/restaurants/${restaurant.id}`} className="inline-flex items-center gap-1 text-[13px] font-semibold text-forest hover:underline">
            View details <ArrowRightIcon size={13} />
          </Link>
        </div>
      </article>
    </li>
  );
}
