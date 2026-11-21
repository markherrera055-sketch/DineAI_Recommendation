import { lazy, Suspense, useEffect, useRef, useState } from 'react';
import { Link, useLocation, useParams } from 'react-router';
import FavoriteButton from '../../components/restaurant/FavoriteButton';
import { OpenNowTag, RestaurantImage } from '../../components/restaurant/RestaurantCard';
import ReviewsSection from '../../components/restaurant/ReviewsSection';
import Button from '../../components/ui/Button';
import Card from '../../components/ui/Card';
import { ChevronDownIcon, ClockIcon, MailIcon, MapPinIcon, PhoneIcon } from '../../components/ui/Icons';
import { ErrorPanel, LoadingPanel } from '../../components/ui/PageStates';
import { RatingBadge } from '../../components/ui/StarRating';
import { useApiData } from '../../hooks/useApiData';
import { cn } from '../../lib/cn';
import { SOURCES, trackInteraction } from '../../lib/endpoints';
import { formatPrice, formatPriceRange } from '../../lib/restaurants';

// Leaflet is only downloaded for restaurants that have a map pin.
const LocationMap = lazy(() => import('../../components/map/LocationMap'));

const KNOWN_SOURCES = Object.values(SOURCES);

/** Dishes grouped under their food category, in the order Laravel returns them. */
function groupMenu(menu) {
  const groups = new Map();
  for (const dish of menu) {
    const name = dish.category?.name ?? 'Other dishes';
    groups.set(name, [...(groups.get(name) ?? []), dish]);
  }
  return [...groups.entries()];
}

function Dish({ dish, restaurantId, highlighted = false }) {
  const [open, setOpen] = useState(highlighted);
  const hasDetails = Boolean(dish.description || dish.food_attributes.length || dish.image_url);
  const itemRef = useRef(null);

  // A dish opened from a recommendation is expanded and scrolled into view.
  useEffect(() => {
    if (highlighted) itemRef.current?.scrollIntoView({ block: 'center', behavior: 'smooth' });
  }, [highlighted]);

  function toggle() {
    if (!open) trackInteraction({ restaurantId, type: 'menu_item_click', source: SOURCES.restaurantPage, menuItemId: dish.id });
    setOpen((value) => !value);
  }

  return (
    <li ref={itemRef} className={cn('border-b border-line', highlighted && 'bg-mint/40')}>
      <button type="button" onClick={toggle} aria-expanded={open} className="grid min-h-14 w-full grid-cols-[1fr_auto_20px] items-center gap-3 px-2 py-3 text-left hover:bg-canvas/60">
        <span className="text-[15px] font-medium">{dish.name}</span>
        <span className="text-[15px] font-semibold text-forest">{formatPrice(dish.price)}</span>
        <ChevronDownIcon size={14} className={cn('text-muted transition-transform', open && 'rotate-180', !hasDetails && 'opacity-0')} />
      </button>
      {open && hasDetails && (
        <div className="flex gap-4 px-2 pb-4">
          {dish.image_url && <img src={dish.image_url} alt="" loading="lazy" decoding="async" className="size-20 shrink-0 rounded-lg object-cover" />}
          <div>
            {dish.description && <p className="text-[14px] text-ink">{dish.description}</p>}
            {dish.food_attributes.length > 0 && (
              <p className="mt-2 flex flex-wrap gap-1.5">
                {dish.food_attributes.map((attribute) => (
                  <span key={attribute.value} className="rounded-full bg-mint px-2 py-0.5 text-[11px] font-semibold text-forest">
                    {attribute.label}
                  </span>
                ))}
              </p>
            )}
          </div>
        </div>
      )}
    </li>
  );
}

export default function RestaurantDetails() {
  const { id } = useParams();
  const { state } = useLocation();
  const { data, error, isLoading, reload } = useApiData(`/api/customer/restaurants/${encodeURIComponent(id)}`);
  const restaurant = data?.restaurant;
  const hasPin = restaurant?.latitude != null && restaurant?.longitude != null;
  const tracked = useRef(null);

  const menuRef = useRef(null);
  const menuTracked = useRef(null);

  // One view per visit, attributed to the screen the customer came from.
  useEffect(() => {
    if (!restaurant || tracked.current === restaurant.id) return;
    tracked.current = restaurant.id;
    const source = KNOWN_SOURCES.includes(state?.source) ? state.source : SOURCES.restaurantPage;
    trackInteraction({ restaurantId: restaurant.id, type: 'restaurant_view', source });
  }, [restaurant, state]);

  // "Menu viewed" once per visit, when part of the menu has actually been on screen.
  const restaurantId = restaurant?.id;
  useEffect(() => {
    const menu = menuRef.current;
    if (!restaurantId || !menu || menuTracked.current === restaurantId || typeof IntersectionObserver === 'undefined') return undefined;
    const observer = new IntersectionObserver(
      (entries) => {
        if (!entries.some((entry) => entry.isIntersecting) || menuTracked.current === restaurantId) return;
        menuTracked.current = restaurantId;
        trackInteraction({ restaurantId, type: 'restaurant_menu_view', source: SOURCES.restaurantPage });
        observer.disconnect();
      },
      { threshold: 0.25 },
    );
    observer.observe(menu);
    return () => observer.disconnect();
  }, [restaurantId]);

  if (isLoading && !data) return <LoadingPanel />;
  if (error && !data) {
    return <ErrorPanel error={error} notFoundTitle="Restaurant not found" notFoundMessage="This restaurant isn’t listed on DineAI, or it is no longer available." backTo="/restaurants" backLabel="Browse restaurants" />;
  }
  if (!restaurant) return null;

  const priceRange = formatPriceRange(restaurant.price_range);
  const trackLink = () => trackInteraction({ restaurantId: restaurant.id, type: 'restaurant_link_click', source: SOURCES.restaurantPage });

  return (
    <div className="grid gap-10 lg:grid-cols-[minmax(0,1fr)_400px] xl:grid-cols-[minmax(0,1fr)_456px] xl:gap-[46px]">
      <section>
        <Link to="/restaurants" className="text-[13px] font-semibold text-forest hover:underline tap-target">
          ← All restaurants
        </Link>
        <RestaurantImage imageUrl={restaurant.image_url} className="mt-3 h-[220px] sm:h-[300px]" />

        <h1 className="mt-8 text-[28px] leading-tight font-bold tracking-tight sm:text-[30px]">{restaurant.name}</h1>
        <p className="mt-2 text-[17px] text-muted">
          {[restaurant.cuisine, ...restaurant.categories.map((category) => category.name), restaurant.location].filter(Boolean).join(' • ')}
        </p>
        <div className="mt-4 flex flex-wrap items-center gap-2.5">
          <RatingBadge rating={restaurant.rating} className="h-7 px-3 text-[13px]" />
          <OpenNowTag isOpen={restaurant.is_open_now} />
          {priceRange && <span className="rounded-full bg-white px-3 py-1 text-[13px] font-semibold text-forest">Dishes {priceRange}</span>}
          <span className="text-[13px] text-muted">
            Saved by {restaurant.favorites_count} {restaurant.favorites_count === 1 ? 'customer' : 'customers'}
          </span>
        </div>
        {restaurant.description && <p className="mt-5 max-w-2xl text-[15px] leading-relaxed whitespace-pre-line">{restaurant.description}</p>}

        <div ref={menuRef}>
          <h2 className="mt-[34px] text-[22px] font-bold tracking-tight">Menu</h2>
          {restaurant.menu.length > 0 ? (
            <>
              <p className="mt-1 text-[13px] text-muted">Showing dishes the restaurant marked as available. Tap a dish for details.</p>
              {groupMenu(restaurant.menu).map(([category, dishes]) => (
                <div key={category} className="mt-5 max-w-[560px]">
                  <h3 className="px-2 text-[13px] font-semibold tracking-wide text-tangerine uppercase">{category}</h3>
                  <ul className="mt-1 border-t border-line">
                    {dishes.map((dish) => (
                      <Dish key={dish.id} dish={dish} restaurantId={restaurant.id} highlighted={dish.id === state?.dishId} />
                    ))}
                  </ul>
                </div>
              ))}
            </>
          ) : (
            <p className="mt-3 text-[15px] text-muted">This restaurant hasn’t listed any available dishes yet.</p>
          )}
        </div>

        <ReviewsSection restaurantId={restaurant.id} onSummaryChange={reload} />
      </section>

      <div className="space-y-5 self-start">
        <Card as="aside" className="p-5 sm:p-[26px]">
          <h2 className="text-2xl font-bold tracking-tight">Location &amp; directions</h2>
          {hasPin && (
            <div className="mt-4">
              <Suspense fallback={<div className="h-[300px] rounded-xl bg-mint" />}>
                <LocationMap latitude={restaurant.latitude} longitude={restaurant.longitude} name={restaurant.name} />
              </Suspense>
            </div>
          )}
          <h3 className="mt-5 text-lg font-semibold">{restaurant.location}</h3>
          {restaurant.address && (
            <p className="mt-2 flex gap-2 text-[15px]">
              <MapPinIcon size={16} className="mt-0.5 shrink-0 text-forest" />
              {restaurant.address}
            </p>
          )}
          {restaurant.contact_number && (
            <a href={`tel:${restaurant.contact_number.replace(/[^\d+]/g, '')}`} onClick={trackLink} className="mt-2 flex gap-2 text-[15px] text-forest hover:underline">
              <PhoneIcon size={16} className="mt-0.5 shrink-0" />
              {restaurant.contact_number}
            </a>
          )}
          {restaurant.email && (
            <a href={`mailto:${restaurant.email}`} onClick={trackLink} className="mt-2 flex gap-2 text-[15px] break-all text-forest hover:underline">
              <MailIcon size={16} className="mt-0.5 shrink-0" />
              {restaurant.email}
            </a>
          )}

          {hasPin ? (
            <Button
              as={Link}
              to={`/explore?${new URLSearchParams({ restaurant: restaurant.id, municipality: restaurant.municipality ?? '' })}`}
              onClick={trackLink}
              block
              className="mt-6"
            >
              <MapPinIcon size={15} /> Open in maps
            </Button>
          ) : (
            <p className="mt-6 rounded-lg bg-canvas px-3 py-2.5 text-[13px] text-muted">This restaurant hasn’t added a map pin yet, so directions aren’t available.</p>
          )}
          <FavoriteButton restaurantId={restaurant.id} isFavorite={restaurant.is_favorite} className="mt-[13px]" />
        </Card>

        <Card className="p-5 sm:p-[26px]">
          <h2 className="flex items-center gap-2 text-xl font-bold tracking-tight">
            <ClockIcon size={18} className="text-forest" /> Opening hours
          </h2>
          {restaurant.has_opening_hours ? (
            <ul className="mt-3 divide-y divide-line text-[14px]">
              {restaurant.opening_hours.map((day) => (
                <li key={day.day} className="flex justify-between gap-3 py-2">
                  <span className="font-medium">{day.label}</span>
                  <span className={day.closed || day.text === 'Not provided' ? 'text-muted' : ''}>{day.text}</span>
                </li>
              ))}
            </ul>
          ) : (
            <p className="mt-3 text-[14px] text-muted">The restaurant hasn’t provided its opening hours yet.</p>
          )}
          <p className="mt-4 text-xs text-muted">Hours and availability are provided by the restaurant. Please confirm before visiting.</p>
        </Card>
      </div>
    </div>
  );
}
