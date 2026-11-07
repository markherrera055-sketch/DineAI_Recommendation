import { useState } from 'react';
import BarChart, { RankedBars } from '../../components/ui/BarChart';
import Card, { CardTitle } from '../../components/ui/Card';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import { useApiData } from '../../hooks/useApiData';
import { cn } from '../../lib/cn';
import { shortDay } from '../../lib/format';
import { formatPriceRange } from '../../lib/restaurants';

const PERIODS = [7, 30, 90];

function PeriodTabs({ value, onChange }) {
  return (
    <div role="tablist" aria-label="Period" className="flex gap-1 rounded-full bg-white p-1 ring-1 ring-line">
      {PERIODS.map((days) => (
        <button
          key={days}
          type="button"
          role="tab"
          aria-selected={value === days}
          onClick={() => onChange(days)}
          className={cn('h-8 rounded-full px-3.5 text-[13px] font-medium', value === days ? 'bg-forest text-white' : 'text-ink hover:bg-mint')}
        >
          {days} days
        </button>
      ))}
    </div>
  );
}

function Engagement({ days }) {
  const { data, error, isLoading } = useApiData('/api/owner/analytics/engagement', { days });
  if (error && !data) return <ErrorPanel error={error} />;
  if (!data) return <LoadingPanel />;

  const engagement = data.data;
  const views = engagement.daily.map((day) => ({ label: shortDay(day.date), value: day.restaurant_views }));
  const clicks = engagement.daily.map((day) => ({ label: shortDay(day.date), value: day.menu_item_clicks + day.recommendation_clicks }));

  return (
    <div className={cn('grid gap-6 xl:grid-cols-2', isLoading && 'opacity-60')}>
      <Card as="section" className="p-5 sm:p-6">
        <CardTitle>Restaurant views per day</CardTitle>
        <p className="mt-1 text-sm text-muted">{engagement.totals.restaurant_views} views in the last {engagement.period.days} days.</p>
        <BarChart data={views} unit="views" className="mt-8" />
      </Card>
      <Card as="section" className="p-5 sm:p-6">
        <CardTitle>Dish and recommendation clicks per day</CardTitle>
        <p className="mt-1 text-sm text-muted">
          {engagement.totals.menu_item_clicks} dish clicks and {engagement.totals.recommendation_clicks} recommendation clicks.
        </p>
        <BarChart data={clicks} unit="clicks" className="mt-8" />
      </Card>
      <Card as="section" className="p-5 sm:p-6">
        <CardTitle>Where customers found you</CardTitle>
        <div className="mt-5">
          <RankedBars
            unit="events"
            emptyMessage="No customer activity in this period yet."
            items={engagement.sources.filter((source) => source.total > 0).map((source) => ({ key: source.source, label: source.label, value: source.total }))}
          />
        </div>
      </Card>
      <Card as="section" className="p-5 sm:p-6">
        <CardTitle>Most clicked dishes</CardTitle>
        <div className="mt-5">
          <RankedBars unit="clicks" emptyMessage="No dish clicks in this period yet." items={engagement.top_menu_items.map((item) => ({ key: item.id, label: item.name, value: item.clicks }))} />
        </div>
      </Card>
    </div>
  );
}

export default function Insights() {
  const [days, setDays] = useState(30);
  const { data, error, isLoading } = useApiData('/api/owner/insights');

  if (isLoading && !data) return <LoadingPanel />;
  if (error && !data) return <ErrorPanel error={error} notFoundTitle="Insights unavailable" />;

  const insights = data.data;
  const demand = insights.local_category_demand;
  const ratedMonths = insights.rating_trend.filter((month) => month.count > 0);

  return (
    <>
      <PageHeader title="Customer insights" subtitle="Engagement and preferences from real customer activity on DineAI. Customers are never identified individually.">
        <PeriodTabs value={days} onChange={setDays} />
      </PageHeader>

      <div className="mt-7">
        <Engagement days={days} />
      </div>

      <div className="mt-6 grid gap-6 xl:grid-cols-2">
        <Card as="section" className="p-5 sm:p-6">
          <CardTitle>Food categories wanted in {demand.municipality_label}</CardTitle>
          <p className="mt-1 text-sm text-muted">
            From {demand.customers} {demand.customers === 1 ? 'customer' : 'customers'} whose preferred municipality is {demand.municipality_label}.
          </p>
          <div className="mt-5">
            <RankedBars
              unit="customers"
              emptyMessage={`No customers prefer ${demand.municipality_label} yet.`}
              items={demand.categories.map((category) => ({
                key: category.id,
                label: category.name,
                sublabel: category.served ? '· you serve this' : '· not on your menu',
                value: category.value,
              }))}
            />
          </div>
        </Card>

        <Card as="section" className="p-5 sm:p-6">
          <CardTitle>Budgets of local customers</CardTitle>
          <p className="mt-1 text-sm text-muted">
            How many of your available dishes each budget can afford{insights.price_range ? ` (your prices: ${formatPriceRange(insights.price_range)})` : ''}.
          </p>
          <ul className="mt-5 divide-y divide-line text-sm">
            {insights.local_budget_preferences.map((budget) => (
              <li key={budget.value} className="flex items-center justify-between gap-3 py-2.5">
                <span className="font-medium">{budget.label}</span>
                <span className="text-muted">
                  {budget.customers} {budget.customers === 1 ? 'customer' : 'customers'} · {budget.affordable_dishes}/{budget.total_dishes} dishes fit
                </span>
              </li>
            ))}
          </ul>
        </Card>

        <Card as="section" className="p-5 sm:p-6">
          <CardTitle>Your audience’s preferred categories</CardTitle>
          <p className="mt-1 text-sm text-muted">
            Among the {insights.audience_categories.customers} {insights.audience_categories.customers === 1 ? 'customer' : 'customers'} who viewed, saved or reviewed your
            restaurant.
          </p>
          <div className="mt-5">
            <RankedBars
              unit="customers"
              emptyMessage="No customers have interacted with your restaurant yet."
              items={insights.audience_categories.categories.map((category) => ({ key: category.id, label: category.name, value: category.value }))}
            />
          </div>
        </Card>

        <Card as="section" className="p-5 sm:p-6">
          <CardTitle>Rating trend</CardTitle>
          <p className="mt-1 text-sm text-muted">Average visible rating per month, last six months.</p>
          {ratedMonths.length === 0 ? (
            <p className="mt-5 text-sm text-muted">No reviews in the last six months.</p>
          ) : (
            <ul className="mt-5 divide-y divide-line text-sm">
              {insights.rating_trend.map((month) => (
                <li key={month.month} className="flex justify-between py-2">
                  <span>{month.label}</span>
                  <span className={month.average == null ? 'text-muted' : 'font-semibold'}>
                    {month.average == null ? 'No reviews' : `${month.average.toFixed(1)} ★ · ${month.count} ${month.count === 1 ? 'review' : 'reviews'}`}
                  </span>
                </li>
              ))}
            </ul>
          )}
          <h3 className="mt-6 text-sm font-semibold">New favorites per week</h3>
          <BarChart
            className="mt-6"
            height={110}
            unit="new favorites"
            data={insights.favorites_trend.map((week) => ({ label: `Week of ${shortDay(week.week_start)}`, tick: shortDay(week.week_start), value: week.count }))}
          />
        </Card>
      </div>
    </>
  );
}
