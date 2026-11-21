import { Link } from 'react-router';
import RestaurantStatusBanner from '../../components/owner/RestaurantStatusBanner';
import Button from '../../components/ui/Button';
import Card, { CardTitle } from '../../components/ui/Card';
import EmptyState from '../../components/ui/EmptyState';
import { ArrowRightIcon, StoreIcon } from '../../components/ui/Icons';
import { MetricCard, ProgressBar } from '../../components/ui/Metric';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import { StarDisplay } from '../../components/ui/StarRating';
import { useApiData } from '../../hooks/useApiData';
import { formatDate } from '../../lib/format';
import { formatPrice } from '../../lib/restaurants';

export default function Dashboard() {
  const { data, error, isLoading } = useApiData('/api/owner/dashboard');

  if (isLoading && !data) return <LoadingPanel />;
  if (error && !data) return <ErrorPanel error={error} />;

  const dashboard = data.data;
  const restaurant = dashboard.restaurant;

  if (!restaurant) {
    return (
      <>
        <PageHeader title="Owner dashboard" subtitle="Your restaurant’s performance on DineAI." />
        <EmptyState
          className="mt-7"
          icon={StoreIcon}
          title="No restaurant assigned yet"
          message="A DineAI administrator links your account to your restaurant. Once it’s assigned, its details, menu and performance appear here automatically."
        />
      </>
    );
  }

  if (restaurant.is_archived) {
    return (
      <>
        <PageHeader title={restaurant.name} subtitle="Owner dashboard" />
        <RestaurantStatusBanner restaurant={restaurant} className="mt-7" />
      </>
    );
  }

  const engagement = dashboard.engagement_30d;
  const maxClicks = Math.max(1, ...dashboard.popular_menu_items.map((item) => item.clicks));
  const demand = dashboard.preference_insights;

  return (
    <>
      <PageHeader title={restaurant.name} subtitle={`Owner dashboard · ${restaurant.municipality_label}`}>
        <Button as={Link} to="/owner/restaurant" variant="outline">
          Edit restaurant &amp; menu
        </Button>
      </PageHeader>
      <RestaurantStatusBanner restaurant={restaurant} className="mt-6" />

      <div className="mt-7 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <MetricCard label="Menu items" value={dashboard.menu.total} note={`${dashboard.menu.available} available · ${dashboard.menu.unavailable} unavailable`} />
        <MetricCard
          label="Average rating"
          value={dashboard.rating.average != null ? dashboard.rating.average.toFixed(1) : '—'}
          note={`${dashboard.rating.count} visible ${dashboard.rating.count === 1 ? 'review' : 'reviews'}`}
        />
        <MetricCard label="Favorites" value={dashboard.favorites.total} note={`+${dashboard.favorites.last_30_days} in the last 30 days`} />
        <MetricCard label="Restaurant views (30 days)" value={engagement.restaurant_views} note={`Shown in ${dashboard.recommended_30d} recommendation lists`} />
      </div>

      <div className="mt-6 grid gap-6 xl:grid-cols-2">
        <Card as="section" className="p-5 sm:p-6">
          <CardTitle>Customer engagement · last 30 days</CardTitle>
          <dl className="mt-5 grid grid-cols-3 gap-4 text-center">
            {[
              ['Restaurant views', engagement.restaurant_views],
              ['Dish clicks', engagement.menu_item_clicks],
              ['Recommendation clicks', engagement.recommendation_clicks],
            ].map(([label, value]) => (
              <div key={label} className="rounded-xl bg-canvas px-2 py-4">
                <dt className="text-[12px] text-muted">{label}</dt>
                <dd className="mt-1 text-2xl font-bold">{value}</dd>
              </div>
            ))}
          </dl>

          <h3 className="mt-7 text-sm font-semibold">Most clicked dishes</h3>
          {dashboard.popular_menu_items.length === 0 ? (
            <p className="mt-2 text-sm text-muted">No dish clicks yet. Clicks are counted when customers open a dish on your restaurant page.</p>
          ) : (
            <ul className="mt-4 space-y-4">
              {dashboard.popular_menu_items.map((item) => (
                <li key={item.id}>
                  <p className="flex justify-between text-sm">
                    <span className="font-semibold">{item.name}</span>
                    <span className="text-muted">{formatPrice(item.price)}</span>
                  </p>
                  <div className="mt-1 flex items-center gap-3">
                    <ProgressBar percent={(item.clicks / maxClicks) * 100} label={`${item.name}: ${item.clicks} clicks`} className="h-2 flex-1" />
                    <span className="w-[62px] shrink-0 text-xs text-muted">
                      {item.clicks} {item.clicks === 1 ? 'click' : 'clicks'}
                    </span>
                  </div>
                </li>
              ))}
            </ul>
          )}
        </Card>

        <Card as="section" className="p-5 sm:p-6">
          <div className="flex items-start justify-between gap-3">
            <CardTitle>Recent reviews</CardTitle>
            <Link to="/owner/reviews" className="inline-flex items-center gap-1 text-[13px] font-semibold text-forest hover:underline tap-target">
              All reviews <ArrowRightIcon size={12} />
            </Link>
          </div>
          {dashboard.recent_reviews.length === 0 ? (
            <p className="mt-4 text-sm text-muted">No reviews yet.</p>
          ) : (
            <ul className="mt-4 divide-y divide-line">
              {dashboard.recent_reviews.map((review) => (
                <li key={review.id} className="py-3">
                  <p className="flex flex-wrap items-center justify-between gap-2 text-sm">
                    <span className="flex items-center gap-2 font-semibold">
                      {review.reviewer} <StarDisplay value={review.rating} size={12} />
                    </span>
                    <span className="text-[12px] text-muted">{formatDate(review.created_at)}</span>
                  </p>
                  {review.comment && <p className="mt-1 text-[14px] text-ink">{review.comment}</p>}
                </li>
              ))}
            </ul>
          )}
        </Card>
      </div>

      <Card as="section" className="mt-6 p-5 sm:p-6">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <CardTitle>What customers in {demand.municipality_label} prefer</CardTitle>
            <p className="mt-1 text-sm text-muted">
              Food categories chosen by the {demand.customers} {demand.customers === 1 ? 'customer' : 'customers'} whose preferred municipality is {demand.municipality_label}.
            </p>
          </div>
          <Link to="/owner/insights" className="inline-flex items-center gap-1 text-[13px] font-semibold text-forest hover:underline tap-target">
            More insights <ArrowRightIcon size={12} />
          </Link>
        </div>
        {demand.categories.length === 0 ? (
          <p className="mt-4 text-sm text-muted">No customers have chosen {demand.municipality_label} as their preferred municipality yet.</p>
        ) : (
          <ul className="mt-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            {demand.categories.map((category) => (
              <li key={category.id} className="rounded-xl bg-canvas px-4 py-3">
                <p className="text-sm font-semibold">{category.name}</p>
                <p className="text-[13px] text-muted">
                  {category.value} {category.value === 1 ? 'customer' : 'customers'}
                </p>
                <p className={category.served ? 'mt-1 text-[12px] font-semibold text-forest' : 'mt-1 text-[12px] font-semibold text-tangerine'}>
                  {category.served ? 'You serve this' : 'Not on your menu yet'}
                </p>
              </li>
            ))}
          </ul>
        )}
      </Card>
    </>
  );
}
