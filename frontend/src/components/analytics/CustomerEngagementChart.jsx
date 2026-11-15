import { memo, useMemo, useState } from 'react';
import { CartesianGrid, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { useAnalyticsSection } from '../../hooks/useAnalyticsSection';
import { analyticsApi } from '../../lib/analyticsApi';
import ChartPanel from './ChartPanel';
import { ChangeBadge, ChartTooltip, Legend, SimpleTable } from './ChartParts';
import { ANIMATION, axisProps, formatNumber, GRID, SERIES, withBucketLabels } from './chartTheme';

/** Fixed colour per interaction type, so hiding a series never repaints the others. */
const COLORS = {
  restaurant_view: SERIES[0],
  menu_item_click: SERIES[1],
  recommendation_click: SERIES[2],
  search: SERIES[3],
  favorite_added: SERIES[4],
  review_posted: SERIES[5],
};

function changeOf(current, previous) {
  return previous > 0 ? Math.round(((current - previous) / previous) * 1000) / 10 : null;
}

/** Customer interactions over time, one line per kind of interaction (E). */
function CustomerEngagementChart({ params, scope, className }) {
  const [hidden, setHidden] = useState([]);
  const section = useAnalyticsSection(analyticsApi.engagement, params);
  const report = section.data?.data;
  const interval = section.data?.filters.interval ?? params.interval;
  const series = useMemo(() => (report ? withBucketLabels(report.series, interval) : []), [report, interval]);
  const types = report?.types ?? [];
  const previousTotal = types.reduce((sum, type) => sum + type.previous_total, 0);
  const toggle = (key) => setHidden((current) => (current.includes(key) ? current.filter((item) => item !== key) : [...current, key]));

  return (
    <ChartPanel
      title="Customer engagement"
      description="Restaurant views, dish opens, recommendation clicks, searches, favorites and reviews over time."
      scope={scope}
      section={section}
      className={className}
      height={280}
      isEmpty={report?.total === 0}
      emptyTitle="No customer activity in this range"
      emptyMessage="Interactions are recorded as customers browse restaurants, open dishes, save favorites and post reviews."
      headerExtra={
        report && (
          <div className="space-y-3">
            <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1">
              <span className="text-[24px] leading-none font-bold tracking-tight">{formatNumber(report.total)}</span>
              <span className="text-[13px] text-muted">interactions</span>
              <ChangeBadge change={changeOf(report.total, previousTotal)} />
            </div>
            <Legend shape="line" onToggle={toggle} hidden={hidden} items={types.map((type) => ({ key: type.key, label: type.label, color: COLORS[type.key], value: formatNumber(type.total) }))} />
          </div>
        )
      }
      table={() => (
        <SimpleTable
          caption="Customer engagement"
          columns={[{ key: 'label', label: 'Period' }, ...types.map((type) => ({ key: type.key, label: type.label, align: 'right' }))]}
          rows={series}
        />
      )}
    >
      {() => (
        <>
          <div className="h-[280px]">
            <ResponsiveContainer width="100%" height="100%">
              <LineChart data={series} margin={{ top: 8, right: 8, bottom: 0, left: -16 }}>
                <CartesianGrid vertical={false} stroke={GRID} />
                <XAxis dataKey="tick" {...axisProps} minTickGap={16} />
                <YAxis {...axisProps} allowDecimals={false} axisLine={false} width={48} />
                <Tooltip cursor={{ stroke: '#6b7a72', strokeOpacity: 0.35 }} content={<ChartTooltip />} />
                {types
                  .filter((type) => !hidden.includes(type.key))
                  .map((type) => (
                    <Line
                      key={type.key}
                      type="monotone"
                      dataKey={type.key}
                      name={type.label}
                      stroke={COLORS[type.key]}
                      strokeWidth={2}
                      dot={false}
                      activeDot={{ r: 4, stroke: '#fff', strokeWidth: 2 }}
                      {...ANIMATION}
                    />
                  ))}
              </LineChart>
            </ResponsiveContainer>
          </div>
          <div className="mt-4 flex flex-wrap gap-x-6 gap-y-2 border-t border-line pt-3 text-[12px] text-muted">
            {report.searches_excluded ? (
              <span>Searches aren’t tied to a restaurant, so they’re left out while a municipality or category filter is on.</span>
            ) : report.top_searches.length > 0 ? (
              <span>
                <span className="font-semibold text-ink">Top searches:</span>{' '}
                {report.top_searches.map((search, index) => (
                  <span key={search.query}>
                    {index > 0 && ', '}“{search.query}” ({formatNumber(search.value)})
                  </span>
                ))}
              </span>
            ) : (
              <span>No searches in this range.</span>
            )}
            <span>Click a legend item to hide or show its line.</span>
          </div>
        </>
      )}
    </ChartPanel>
  );
}

export default memo(CustomerEngagementChart);
