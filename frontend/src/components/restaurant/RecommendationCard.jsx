import { Link } from 'react-router';
import { SOURCES, trackInteraction } from '../../lib/endpoints';
import { formatPrice, restaurantTags } from '../../lib/restaurants';
import Badge from '../ui/Badge';
import { ArrowRightIcon, CheckIcon } from '../ui/Icons';
import { RatingBadge } from '../ui/StarRating';
import { OpenNowTag, RestaurantImage } from './RestaurantCard';

/**
 * A recommendation from the engine: the restaurant, its documented preference match,
 * the reasons it was picked, and the dishes that fit best.
 */
export default function RecommendationCard({ recommendation, source = SOURCES.discover, compact = false }) {
  const { restaurant, match, reasons, dishes } = recommendation;
  const tags = restaurantTags(restaurant);
  const open = () => trackInteraction({ restaurantId: restaurant.id, type: 'recommendation_click', source });

  return (
    <article className="flex flex-col rounded-2xl border border-line bg-white p-4 pb-5">
      {(!compact || restaurant.image_url) && <RestaurantImage imageUrl={restaurant.image_url} className={compact ? 'mb-3 h-[110px]' : 'h-[142px]'} />}
      <div className={compact ? '' : 'px-0.5 pt-[18px]'}>
        <div className="flex flex-wrap items-center gap-2">
          {match != null && (
            <Badge title="Preference match: how well this restaurant fits the food categories, budget, location and dish preferences you saved.">
              {match}% match
            </Badge>
          )}
          <RatingBadge rating={restaurant.rating} />
          <OpenNowTag isOpen={restaurant.is_open_now} />
        </div>
        <h3 className="mt-3 text-[19px] leading-snug font-bold tracking-tight">{restaurant.name}</h3>
        <p className="mt-1 text-[13px] text-muted">{[restaurant.municipality_label, ...tags].join(' • ')}</p>
        {compact && restaurant.address && <p className="mt-0.5 text-[12px] text-muted">{restaurant.address}</p>}

        {reasons.length > 0 && (
          <ul className="mt-3 space-y-1.5" aria-label="Why it was recommended">
            {reasons.slice(0, compact ? 3 : 4).map((reason) => (
              <li key={reason.factor} className="flex gap-2 text-[13px] text-ink">
                <CheckIcon size={14} className="mt-0.5 shrink-0 text-forest" />
                {reason.text}
              </li>
            ))}
          </ul>
        )}

        {dishes.length > 0 && (
          <div className="mt-4 rounded-xl bg-canvas px-3 py-2.5">
            <p className="text-[11px] font-semibold tracking-wide text-muted uppercase">Dishes for you</p>
            <ul className="mt-1.5 space-y-1">
              {dishes.map((dish) => (
                <li key={dish.id} className="flex justify-between gap-3 text-[13px]">
                  <span className="truncate">{dish.name}</span>
                  <span className="font-semibold whitespace-nowrap text-forest">{formatPrice(dish.price)}</span>
                </li>
              ))}
            </ul>
          </div>
        )}

        <Link
          to={`/restaurants/${restaurant.id}`}
          state={{ source }}
          onClick={open}
          className="mt-4 inline-flex items-center gap-1 text-[13px] font-semibold text-forest hover:underline tap-target"
        >
          View restaurant <ArrowRightIcon size={13} />
        </Link>
      </div>
    </article>
  );
}
