import { Link } from 'react-router';
import { formatPrice, formatPriceRange, restaurantTags } from '../../lib/restaurants';
import { ArrowRightIcon, MapPinIcon, StreetViewIcon } from '../ui/Icons';

/** Popup content for a restaurant pin, shared by the 2D and 3D maps. */
export default function RestaurantPopup({ restaurant, onStreetView }) {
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
      <div className="mt-3 flex items-center justify-between gap-3">
        <Link to={`/restaurants/${restaurant.id}`} className="inline-flex items-center gap-1 text-[13px] font-semibold text-forest hover:underline">
          View details <ArrowRightIcon size={13} />
        </Link>
        {onStreetView && (
          <button
            type="button"
            onClick={() => onStreetView(restaurant)}
            className="inline-flex items-center gap-1 text-[13px] font-semibold text-tangerine hover:underline"
          >
            <StreetViewIcon size={14} /> Street View
          </button>
        )}
      </div>
    </div>
  );
}
