import { Link } from 'react-router';
import { SOURCES, trackInteraction } from '../../lib/endpoints';
import { formatPrice } from '../../lib/restaurants';
import Badge from '../ui/Badge';
import { CheckIcon } from '../ui/Icons';
import { RatingBadge } from '../ui/StarRating';
import { RestaurantImage } from './RestaurantCard';

/**
 * A dish picked by the engine for the customer's preferences, with the restaurant that
 * serves it. Opening it goes to the restaurant page with the dish expanded.
 */
export default function DishRecommendationCard({ recommendation, source = SOURCES.discover }) {
  const { dish, restaurant, match, reasons } = recommendation;
  const open = () => trackInteraction({ restaurantId: restaurant.id, type: 'menu_item_click', source, menuItemId: dish.id });

  return (
    <article className="relative flex flex-col rounded-2xl border border-line bg-white p-3 pb-4 transition-colors focus-within:border-forest hover:border-forest/40">
      <RestaurantImage imageUrl={dish.image_url} className="h-[120px]" />
      <div className="flex flex-1 flex-col px-1 pt-3">
        <div className="flex flex-wrap items-center gap-2">
          {match != null && (
            <Badge title="Dish match: how well this dish fits the food categories, dish preferences and location you saved.">{match}% match</Badge>
          )}
          {dish.category && <span className="text-[12px] text-muted">{dish.category}</span>}
        </div>
        <div className="mt-2 flex items-start justify-between gap-3">
          <h3 className="text-[16px] leading-snug font-bold tracking-tight">
            <Link to={`/restaurants/${restaurant.id}`} state={{ source, dishId: dish.id }} onClick={open} className="after:absolute after:inset-0 focus:outline-none">
              {dish.name}
            </Link>
          </h3>
          <span className="text-[15px] font-bold whitespace-nowrap text-forest">{formatPrice(dish.price)}</span>
        </div>
        <p className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-[12px] text-muted">
          <span className="font-medium text-ink">{restaurant.name}</span>
          <span>{restaurant.municipality_label}</span>
          <RatingBadge rating={restaurant.rating} />
        </p>

        {reasons.length > 0 && (
          <ul className="mt-3 space-y-1" aria-label="Why it was recommended">
            {reasons.slice(0, 2).map((reason) => (
              <li key={reason.factor} className="flex gap-1.5 text-[12px] text-ink">
                <CheckIcon size={13} className="mt-0.5 shrink-0 text-forest" />
                {reason.text}
              </li>
            ))}
          </ul>
        )}
      </div>
    </article>
  );
}
