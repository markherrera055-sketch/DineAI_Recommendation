import { lazy, Suspense } from 'react';
import { useParams } from 'react-router';
import Badge, { SampleTag } from '../../components/ui/Badge';
import Button from '../../components/ui/Button';
import Card from '../../components/ui/Card';
import { ArrowUpRightIcon, StarIcon } from '../../components/ui/Icons';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import { useNotice } from '../../context/NoticeContext';
import { useSampleData } from '../../hooks/useSampleData';
import { openStreetMapUrl } from '../../lib/restaurants';

// Leaflet is only downloaded for restaurants that have a real map pin.
const LocationMap = lazy(() => import('../../components/map/LocationMap'));

const GRID_X = [14, 80, 146, 212, 278, 344];
const GRID_Y = [26, 91, 156, 221, 286];

/** Static illustration standing in for a real map. */
function MapPlaceholder() {
  return (
    <svg viewBox="0 0 404 370" role="img" aria-label="Illustrative map placeholder showing the restaurant pin" className="h-auto w-full rounded-xl bg-[#dfe9da]">
      {GRID_X.map((x) => (
        <line key={`x${x}`} x1={x} y1="12" x2={x} y2="358" stroke="#c9dcc3" strokeWidth="1" />
      ))}
      {GRID_Y.map((y) => (
        <line key={`y${y}`} x1="12" y1={y} x2="392" y2={y} stroke="#c9dcc3" strokeWidth="1" />
      ))}
      <g stroke="#b5d3ae" strokeWidth="8" strokeLinecap="round">
        <line x1="34" y1="84" x2="366" y2="84" />
        <line x1="60" y1="34" x2="60" y2="310" />
        <line x1="172" y1="30" x2="172" y2="342" />
        <line x1="268" y1="56" x2="268" y2="336" />
      </g>
      <circle cx="166" cy="172" r="24" fill="#195f49" />
      <circle cx="164" cy="168" r="6" fill="#ffffff" />
      <text x="199" y="176" fill="#195f49" fontSize="15" fontWeight="600" fontFamily="inherit">
        Restaurant
      </text>
    </svg>
  );
}

export default function RestaurantDetails() {
  const { id } = useParams();
  const { notifyPreview } = useNotice();
  const { data, error, isLoading } = useSampleData(`/api/customer/restaurants/${encodeURIComponent(id)}`);
  const restaurant = data?.restaurant;
  // Registered restaurants (is_sample: false) only show the details DineAI actually stores.
  const isSample = data?.is_sample !== false;
  const hasPin = restaurant?.latitude != null && restaurant?.longitude != null;

  return (
    <>
      <PageHeader
        title="Restaurant details"
        subtitle={isSample ? 'Ranked by preference match, budget, and distance.' : 'From DineAI’s registered restaurant listings.'}
      />

      {isLoading && <LoadingPanel />}
      {error && (
        <div className="mt-7">
          <ErrorPanel error={error} notFoundTitle="Restaurant not found" backTo="/discover" backLabel="Back to Discover" />
        </div>
      )}

      {restaurant && (
        <div className="mt-7 grid gap-10 lg:grid-cols-[minmax(0,1fr)_400px] xl:grid-cols-[minmax(0,1fr)_456px] xl:gap-[46px]">
          <section>
            <div className="relative flex h-[220px] items-center justify-center rounded-2xl bg-mint-strong sm:h-[300px]">
              {restaurant.badge && (
                <Badge tone="white" className="absolute top-5 left-[22px] min-w-[128px]">
                  {restaurant.badge}
                </Badge>
              )}
              <span className="-mt-8 text-[56px]" aria-hidden="true">
                {restaurant.emoji ?? '🍽️'}
              </span>
              {isSample && <SampleTag className="absolute right-5 bottom-5" />}
            </div>

            <h2 className="mt-8 text-[28px] leading-tight font-bold tracking-tight sm:text-[30px]">{restaurant.name}</h2>
            <p className="mt-2 text-[17px] text-muted">{[...restaurant.tags, restaurant.location].join(' • ')}</p>
            {(restaurant.rating != null || restaurant.match != null) && (
              <div className="mt-4 flex flex-wrap gap-3">
                {restaurant.rating != null && (
                  <Badge className="sm:min-w-[205px]">
                    {restaurant.rating} <StarIcon size={11} className="mx-0.5 fill-current" /> Customer rating
                  </Badge>
                )}
                {restaurant.match != null && <Badge className="sm:min-w-[190px]">{restaurant.match}% preference match</Badge>}
              </div>
            )}

            <h3 className="mt-[34px] text-[22px] font-bold tracking-tight">Menu highlights</h3>
            {restaurant.menu.length > 0 ? (
              <ul className="mt-4 max-w-[430px] border-t border-line">
                {restaurant.menu.map((dish) => (
                  <li key={dish.name} className="grid h-14 grid-cols-[1fr_auto] items-center border-b border-line px-2 sm:grid-cols-[1fr_104px]">
                    <span className="text-[15px] font-medium">{dish.name}</span>
                    <span className="text-[15px] font-semibold text-forest">{dish.price}</span>
                  </li>
                ))}
              </ul>
            ) : (
              <p className="mt-3 text-[15px] text-muted">This restaurant hasn’t listed its menu yet.</p>
            )}
          </section>

          <Card as="aside" className="self-start p-5 sm:p-[26px]">
            <h2 className="text-2xl font-bold tracking-tight">Location &amp; directions</h2>
            <div className="mt-4">
              {hasPin ? (
                <Suspense fallback={<div className="h-[300px] rounded-xl bg-mint" />}>
                  <LocationMap latitude={restaurant.latitude} longitude={restaurant.longitude} name={restaurant.name} />
                </Suspense>
              ) : (
                <MapPlaceholder />
              )}
            </div>
            <h3 className="mt-[30px] text-lg font-semibold">{restaurant.location}</h3>
            {isSample ? (
              <p className="mt-2 text-[13px] text-muted">Map and distance are illustrative in this mockup.</p>
            ) : (
              restaurant.address && <p className="mt-2 text-[15px] text-ink">{restaurant.address}</p>
            )}

            {hasPin ? (
              <Button as="a" href={openStreetMapUrl(restaurant.latitude, restaurant.longitude)} target="_blank" rel="noreferrer" block className="mt-[42px]">
                Open in maps <ArrowUpRightIcon size={12} />
              </Button>
            ) : (
              <Button block className="mt-[42px]" onClick={() => notifyPreview('Opening directions in maps')}>
                Open in maps <ArrowUpRightIcon size={12} />
              </Button>
            )}
            <Button block variant="outline" className="mt-[13px]" onClick={() => notifyPreview('Saving to favorites')}>
              Save to favorites <StarIcon size={12} />
            </Button>
            <p className="mt-[22px] text-xs text-muted">Confirm hours and menu availability with the restaurant.</p>
          </Card>
        </div>
      )}
    </>
  );
}
