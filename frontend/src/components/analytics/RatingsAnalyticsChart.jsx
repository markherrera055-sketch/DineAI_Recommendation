import { memo, useMemo } from 'react';
import { Bar, BarChart, CartesianGrid, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { useAnalyticsSection } from '../../hooks/useAnalyticsSection';
import { analyticsApi } from '../../lib/analyticsApi';
import { StarIcon } from '../ui/Icons';
import ChartPanel from './ChartPanel';
import { ChartTooltip, SimpleTable } from './ChartParts';
import { ANIMATION, axisProps, BRAND, formatNumber, GRID, withBucketLabels } from './chartTheme';

function ratingDelta(current, previous) {
  if (current == null || previous == null) return null;
  const delta = Math.round((current - previous) * 100) / 100;
  return { delta, text: `${delta > 0 ? '+' : delta < 0 ? '−' : '±'}${Math.abs(delta).toFixed(2)} vs previous period` };
}

/**
 * Average rating, the 1–5 star distribution and review trend (G). Review counts and
 * average rating are separate small charts rather than one chart with two y-axes.
 */
function RatingsAnalyticsChart({ params, scope, className }) {
  const section = useAnalyticsSection(analyticsApi.ratings, params);
  const report = section.data?.data;
  const interval = section.data?.filters.interval ?? params.interval;
  const trend = useMemo(() => (report ? withBucketLabels(report.trend, interval) : []), [report, interval]);
  const maxStars = Math.max(1, ...(report?.distribution ?? []).map((row) => row.reviews));
  const delta = report ? ratingDelta(report.average, report.previous_average) : null;

  return (
    <ChartPanel
      title="Ratings & reviews"
      description="Visible customer reviews; hidden (moderated) reviews are excluded."
      scope={scope}
      section={section}
      className={className}
      height={300}
      isEmpty={report?.count === 0}
      emptyTitle="No reviews in this range"
      emptyMessage={
        report?.overall_count > 0
          ? `All-time average is ${report.overall_average.toFixed(2)} ★ from ${formatNumber(report.overall_count)} ${report.overall_count === 1 ? 'review' : 'reviews'}. Try a longer range.`
          : 'Customers haven’t rated any matching restaurant yet.'
      }
      table={() => (
        <div className="space-y-6">
          <SimpleTable
            caption="Rating distribution"
            columns={[
              { key: 'rating', label: 'Stars', render: (row) => `${row.rating} ★` },
              { key: 'reviews', label: 'Reviews', align: 'right' },
            ]}
            rows={report.distribution.map((row) => ({ ...row, key: row.rating }))}
          />
          <SimpleTable
            caption="Review trend"
            columns={[
              { key: 'label', label: 'Period' },
              { key: 'reviews', label: 'Reviews', align: 'right' },
              { key: 'average', label: 'Average rating', align: 'right', render: (row) => (row.average == null ? '—' : row.average.toFixed(2)) },
            ]}
            rows={trend}
          />
        </div>
      )}
    >
      {() => (
        <div className="grid gap-6 md:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
          <div>
            <div className="flex items-end gap-2">
              <span className="text-[40px] leading-none font-bold tracking-tight">{report.average.toFixed(2)}</span>
              <StarIcon size={22} className="mb-1 fill-mango text-mango" />
            </div>
            <p className="mt-1.5 text-[13px] text-muted">
              from {formatNumber(report.count)} {report.count === 1 ? 'review' : 'reviews'}
              {delta && <span className="block">{delta.text}</span>}
            </p>
            {report.overall_average != null && <p className="mt-1 text-[12px] text-muted">All-time: {report.overall_average.toFixed(2)} ★</p>}

            <ol className="mt-5 space-y-2" aria-label="Rating distribution">
              {report.distribution.map((row) => (
                <li key={row.rating} className="flex items-center gap-2 text-[12px]">
                  <span className="w-7 shrink-0 font-semibold text-ink tabular-nums">{row.rating} ★</span>
                  <span className="h-2 flex-1 overflow-hidden rounded-full bg-mint">
                    <span className="block h-full rounded-full bg-forest" style={{ width: `${row.reviews > 0 ? Math.max((row.reviews / maxStars) * 100, 4) : 0}%` }} />
                  </span>
                  <span className="w-8 shrink-0 text-right text-ink tabular-nums">{formatNumber(row.reviews)}</span>
                </li>
              ))}
            </ol>
          </div>

          <div className="min-w-0 space-y-4">
            <div>
              <p className="text-[12px] font-semibold text-muted">Reviews posted</p>
              <div className="mt-1 h-[120px]">
                <ResponsiveContainer width="100%" height="100%">
                  <BarChart data={trend} margin={{ top: 4, right: 4, bottom: 0, left: -24 }} barCategoryGap={2}>
                    <CartesianGrid vertical={false} stroke={GRID} />
                    <XAxis dataKey="tick" {...axisProps} minTickGap={16} />
                    <YAxis {...axisProps} allowDecimals={false} axisLine={false} width={48} />
                    <Tooltip cursor={{ fill: '#f5f7f4' }} content={<ChartTooltip />} />
                    <Bar dataKey="reviews" name="reviews" fill={BRAND} radius={[4, 4, 0, 0]} maxBarSize={24} {...ANIMATION} />
                  </BarChart>
                </ResponsiveContainer>
              </div>
            </div>
            <div>
              <p className="text-[12px] font-semibold text-muted">Average rating</p>
              <div className="mt-1 h-[120px]">
                <ResponsiveContainer width="100%" height="100%">
                  <LineChart data={trend} margin={{ top: 4, right: 4, bottom: 0, left: -24 }}>
                    <CartesianGrid vertical={false} stroke={GRID} />
                    <XAxis dataKey="tick" {...axisProps} minTickGap={16} />
                    <YAxis {...axisProps} domain={[1, 5]} ticks={[1, 3, 5]} axisLine={false} width={48} />
                    <Tooltip
                      cursor={{ stroke: BRAND, strokeOpacity: 0.3 }}
                      content={
                        <ChartTooltip
                          rows={(row) => [{ key: 'average', name: `average from ${row.reviews} ${row.reviews === 1 ? 'review' : 'reviews'}`, formatted: row.average == null ? '—' : `${row.average.toFixed(2)} ★`, color: BRAND }]}
                        />
                      }
                    />
                    <Line type="monotone" dataKey="average" name="average rating" stroke={BRAND} strokeWidth={2} connectNulls dot={{ r: 3, fill: BRAND, stroke: '#fff', strokeWidth: 2 }} {...ANIMATION} />
                  </LineChart>
                </ResponsiveContainer>
              </div>
            </div>
          </div>
        </div>
      )}
    </ChartPanel>
  );
}

export default memo(RatingsAnalyticsChart);
