import { useState } from 'react';
import BarChart, { RankedBars } from '../../components/ui/BarChart';
import Card, { CardTitle } from '../../components/ui/Card';
import { MetricCard } from '../../components/ui/Metric';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import { useApiData } from '../../hooks/useApiData';
import { cn } from '../../lib/cn';
import { shortDay } from '../../lib/format';
import { formatPrice } from '../../lib/restaurants';

const PERIODS = [7, 30, 90];

function Panel({ title, note, children, className }) {
  return (
    <Card as="section" className={cn('p-5 sm:p-6', className)}>
      <CardTitle className="text-lg">{title}</CardTitle>
      {note && <p className="mt-1 text-[13px] text-muted">{note}</p>}
      <div className="mt-5">{children}</div>
    </Card>
  );
}

/** System-wide statistics, all computed by Laravel from stored records. */
export default function AdminAnalytics() {
  const [days, setDays] = useState(30);
  const { data, error, isLoading } = useApiData('/api/admin/analytics', { days });

  if (isLoading && !data) return <LoadingPanel />;
  if (error && !data) return <ErrorPanel error={error} />;

  const report = data.data;
  const recommendations = report.recommendations;
  const series = (key) => report.daily_activity.map((day) => ({ label: shortDay(day.date), value: day[key] }));

  return (
    <div className={cn(isLoading && 'opacity-70')}>
      <PageHeader title="Analytics" subtitle={`Popularity, preferences, ratings and recommendation activity · ${shortDay(report.period.from)} – ${shortDay(report.period.to)}`}>
        <div role="tablist" aria-label="Period" className="flex gap-1 rounded-full bg-white p-1 ring-1 ring-line">
          {PERIODS.map((period) => (
            <button
              key={period}
              type="button"
              role="tab"
              aria-selected={days === period}
              onClick={() => setDays(period)}
              className={cn('h-8 rounded-full px-3.5 text-[13px] font-medium', days === period ? 'bg-forest text-white' : 'text-ink hover:bg-mint')}
            >
              {period} days
            </button>
          ))}
        </div>
      </PageHeader>

      <div className="mt-7 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <MetricCard label="Recommendation lists generated" value={recommendations.lists_generated} note={`${recommendations.customers_served} customers served`} />
        <MetricCard label="Restaurants recommended" value={recommendations.restaurants_shown} note={`${recommendations.empty_results} lists had no match`} />
        <MetricCard label="Recommendation clicks" value={recommendations.clicks} note={recommendations.click_through_rate == null ? 'No recommendations shown yet' : `${recommendations.click_through_rate}% click-through rate`} />
        <MetricCard
          label="Average rating"
          value={report.ratings.average == null ? '—' : report.ratings.average.toFixed(2)}
          note={`${report.ratings.count} visible reviews on the platform`}
        />
      </div>

      <div className="mt-6 grid gap-6 xl:grid-cols-2">
        <Panel title="Restaurant views per day">
          <BarChart data={series('views')} unit="views" />
        </Panel>
        <Panel title="Searches per day">
          <BarChart data={series('searches')} unit="searches" />
        </Panel>

        <Panel title="Popular restaurants" note="Views, dish clicks and recommendation clicks in the period.">
          <RankedBars unit="interactions" emptyMessage="No customer activity in this period." items={report.popular_restaurants.map((item) => ({ key: item.id, label: item.name, sublabel: item.municipality_label, value: item.value }))} />
        </Panel>
        <Panel title="Popular menu items" note="Most opened dishes in the period.">
          <RankedBars
            unit="clicks"
            emptyMessage="No dish clicks in this period."
            items={report.popular_menu_items.map((item) => ({ key: item.id, label: item.name, sublabel: `${item.restaurant ?? ''} · ${formatPrice(item.price)}`, value: item.value }))}
          />
        </Panel>

        <Panel title="Most selected food categories" note="Chosen by customers during personalization (all time).">
          <RankedBars unit="customers" emptyMessage="No customer preferences yet." items={report.category_preferences.filter((item) => item.value > 0).map((item) => ({ key: item.id, label: item.name, value: item.value }))} />
        </Panel>
        <Panel title="Most favorited restaurants">
          <RankedBars unit="saves" emptyMessage="No favorites yet." items={report.most_favorited_restaurants.map((item) => ({ key: item.id, label: item.name, sublabel: item.municipality_label, value: item.value }))} />
        </Panel>

        <Panel title="Customer budgets" note="Usual spending per meal chosen during personalization.">
          <RankedBars unit="customers" emptyMessage="No customer preferences yet." items={report.budget_preferences.map((item) => ({ key: item.value, label: item.label, value: item.customers }))} />
        </Panel>
        <Panel title="Preferred municipalities">
          <RankedBars unit="customers" emptyMessage="No customer preferences yet." items={report.location_preferences.map((item) => ({ key: item.value || 'anywhere', label: item.label, value: item.customers }))} />
        </Panel>

        <Panel title="Top rated restaurants" note="Restaurants with at least two visible reviews.">
          <RankedBars
            unit="★"
            emptyMessage="Not enough reviews yet."
            formatValue={(value) => value.toFixed(1)}
            items={report.top_rated_restaurants.map((item) => ({ key: item.id, label: item.name, sublabel: `${item.reviews_count} reviews`, value: item.value }))}
          />
        </Panel>
        <Panel title="Rating distribution">
          <RankedBars unit="reviews" emptyMessage="No reviews yet." items={[5, 4, 3, 2, 1].map((star) => ({ key: star, label: `${star} star${star === 1 ? '' : 's'}`, value: report.ratings.distribution[star] }))} />
        </Panel>

        <Panel title="Top searches" note="What customers typed into restaurant search (lowercased, no personal details).">
          <RankedBars unit="searches" emptyMessage="No searches in this period." items={report.top_searches.map((item) => ({ key: item.query, label: `“${item.query}”`, value: item.value }))} />
        </Panel>
        <Panel title="Recommendations by screen">
          <RankedBars unit="restaurants shown" emptyMessage="No recommendations yet." items={recommendations.by_context.map((item) => ({ key: item.context, label: item.label, sublabel: `${item.lists} lists`, value: item.shown }))} />
        </Panel>
      </div>
    </div>
  );
}
