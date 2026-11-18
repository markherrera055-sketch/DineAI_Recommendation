import { memo } from 'react';
import { useAnalyticsSection } from '../../hooks/useAnalyticsSection';
import { analyticsApi } from '../../lib/analyticsApi';
import { describeApiError } from '../../lib/api';
import { cn } from '../../lib/cn';
import Card from '../ui/Card';
import { ActivityIcon, ResetIcon, SparkleIcon, StarIcon, StoreIcon, UsersIcon, UtensilsIcon } from '../ui/Icons';
import { ChangeBadge } from './ChartParts';
import { formatNumber } from './chartTheme';

const CARDS = [
  { key: 'customers', label: 'Registered customers', icon: UsersIcon, added: 'new sign-ups' },
  { key: 'restaurants', label: 'Registered restaurants', icon: StoreIcon, added: 'added' },
  { key: 'menu_items', label: 'Menu items', icon: UtensilsIcon, added: 'dishes added' },
  {
    key: 'recommendations',
    label: 'Food recommendations',
    icon: SparkleIcon,
    added: 'shown',
    note: (metric) => `${formatNumber(metric.lists)} recommendation ${metric.lists === 1 ? 'list' : 'lists'} in range`,
  },
  {
    key: 'reviews',
    label: 'Reviews & ratings',
    icon: StarIcon,
    added: 'posted',
    note: (metric) => (metric.average_rating == null ? 'No ratings yet' : `${metric.average_rating.toFixed(1)} ★ average rating`),
  },
  { key: 'interactions', label: 'Customer interactions', icon: ActivityIcon, added: 'recorded' },
];

/** What each card counts, for the info line under the grid. */
const DEFINITIONS = 'Totals are as of the range’s last day. Recommendations count restaurants shown to customers; reviews exclude hidden ones.';

function SummaryCard({ card, metric, days, isLoading }) {
  const Icon = card.icon;

  return (
    <Card className={cn('flex min-h-[156px] flex-col p-4 shadow-sm shadow-ink/[0.03] transition-opacity sm:p-5', isLoading && 'opacity-60')}>
      <div className="flex items-start justify-between gap-3">
        <p className="text-[13px] leading-snug font-medium text-muted">{card.label}</p>
        <span className="flex size-9 shrink-0 items-center justify-center rounded-xl bg-mint text-forest">
          <Icon size={17} />
        </span>
      </div>
      {metric ? (
        <>
          <p className="mt-2 text-[28px] leading-none font-bold tracking-tight">{formatNumber(metric.total)}</p>
          <p className="mt-1.5 text-[12px] text-ink">
            <span className="font-semibold text-forest">+{formatNumber(metric.current)}</span> {card.added} in range
          </p>
          <div className="mt-auto pt-3">
            <ChangeBadge change={metric.change} previousLabel={`previous ${days} days`} />
            {card.note && <p className="mt-1 text-[12px] text-muted">{card.note(metric)}</p>}
          </div>
        </>
      ) : (
        <div className="mt-3 animate-pulse space-y-2" aria-label="Loading">
          <span className="block h-7 w-20 rounded bg-canvas" />
          <span className="block h-3 w-32 rounded bg-canvas" />
          <span className="block h-3 w-24 rounded bg-canvas" />
        </div>
      )}
    </Card>
  );
}

/** Six headline totals, each with additions in the range and change vs the previous period. */
function DashboardSummaryCards({ params, days }) {
  const { data, error, isLoading, reload } = useAnalyticsSection(analyticsApi.summary, params);

  if (error && !data) {
    return (
      <Card className="flex flex-wrap items-center justify-between gap-3 border-danger/30 bg-danger-soft/40 p-4 text-sm">
        <span>
          <span className="font-semibold text-danger">Couldn’t load the summary.</span> <span className="text-muted">{describeApiError(error).message}</span>
        </span>
        <button type="button" onClick={reload} className="inline-flex items-center gap-1.5 font-semibold text-forest hover:underline">
          <ResetIcon size={14} /> Try again
        </button>
      </Card>
    );
  }

  return (
    <section aria-label="Summary" aria-busy={isLoading}>
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-6">
        {CARDS.map((card) => (
          <SummaryCard key={card.key} card={card} metric={data?.data[card.key]} days={days} isLoading={isLoading && data != null} />
        ))}
      </div>
      <p className="mt-2 px-0.5 text-[12px] text-muted">{DEFINITIONS}</p>
    </section>
  );
}

export default memo(DashboardSummaryCards);
