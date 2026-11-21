import { Link } from 'react-router';
import { formatPriceRange, restaurantTags } from '../../lib/restaurants';
import { ArrowRightIcon, MapPinIcon, UtensilsIcon } from '../ui/Icons';
import { RatingBadge } from '../ui/StarRating';
import FavoriteButton from './FavoriteButton';

export function OpenNowTag({ isOpen }) {
  if (isOpen == null) return null;
  return (
    <span className={isOpen ? 'rounded-full bg-mint px-2 py-0.5 text-[11px] font-semibold text-forest' : 'rounded-full bg-canvas px-2 py-0.5 text-[11px] font-semibold text-muted'}>
      {isOpen ? 'Open now' : 'Closed now'}
    </span>
  );
}

/** Photo or a neutral placeholder; never a decorative stand-in that looks like real content. */
export function RestaurantImage({ imageUrl, className = 'h-[150px]' }) {
  return imageUrl ? (
    <img src={imageUrl} alt="" loading="lazy" decoding="async" className={`w-full rounded-xl object-cover ${className}`} />
  ) : (
    <div className={`flex w-full items-center justify-center rounded-xl bg-mint text-sage ${className}`} aria-hidden="true">
      <UtensilsIcon size={34} />
    </div>
  );
}

/**
 * A listed restaurant from `RestaurantSummaryResource`, for browse and favorites lists.
 * `source` is recorded with the click for owner analytics.
 */
export default function RestaurantCard({ restaurant, source, onFavoriteChange }) {
  const tags = restaurantTags(restaurant);
  const priceRange = formatPriceRange(restaurant.price_range);

  return (
    <article className="flex flex-col rounded-2xl bg-white p-4 pb-5">
      <div className="relative">
        <RestaurantImage imageUrl={restaurant.image_url} />
        {restaurant.is_favorite != null && (
          <FavoriteButton variant="icon" restaurantId={restaurant.id} isFavorite={restaurant.is_favorite} onChange={onFavoriteChange} className="absolute top-2.5 right-2.5" />
        )}
      </div>
      <div className="flex flex-1 flex-col px-0.5 pt-4">
        <div className="flex flex-wrap items-center gap-2">
          <RatingBadge rating={restaurant.rating} />
          <OpenNowTag isOpen={restaurant.is_open_now} />
        </div>
        <h3 className="mt-2.5 text-[18px] leading-snug font-bold tracking-tight">{restaurant.name}</h3>
        <p className="mt-1 text-[13px] text-muted">{[restaurant.municipality_label, ...tags].join(' • ')}</p>
        {restaurant.address && (
          <p className="mt-2 flex gap-1.5 text-[13px] text-ink">
            <MapPinIcon size={14} className="mt-0.5 shrink-0 text-forest" />
            {restaurant.address}
          </p>
        )}
        <div className="mt-auto flex items-center justify-between gap-4 pt-4">
          <p className="text-[15px] font-bold text-forest">{priceRange ?? <span className="text-[13px] font-medium text-muted">No dishes listed yet</span>}</p>
          <Link
            to={`/restaurants/${restaurant.id}`}
            state={{ source }}
            className="inline-flex items-center gap-1 text-[13px] font-semibold whitespace-nowrap text-forest hover:underline tap-target"
          >
            View details <ArrowRightIcon size={13} />
          </Link>
        </div>
      </div>
    </article>
  );
}
