import { memo, useMemo } from 'react';
import { Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { useAnalyticsSection } from '../../hooks/useAnalyticsSection';
import { analyticsApi } from '../../lib/analyticsApi';
import ChartPanel from './ChartPanel';
import { ChangeBadge, ChartTooltip, SimpleTable, Stat } from './ChartParts';
import { ANIMATION, axisProps, BRAND, formatNumber, GRID, withBucketLabels } from './chartTheme';

function changeOf(current, previous) {
  return previous > 0 ? Math.round(((current - previous) / previous) * 1000) / 10 : null;
}

/** New customer accounts over time (A). */
function CustomerRegistrationChart({ params, scope, className }) {
  const section = useAnalyticsSection(analyticsApi.registrations, params);
  const report = section.data?.data;
  const interval = section.data?.filters.interval ?? params.interval;
  const series = useMemo(() => (report ? withBucketLabels(report.series, interval) : []), [report, interval]);
  const filtered = params.municipality || params.category;

  return (
    <ChartPanel
      title="Customer registrations"
      description={filtered ? 'New customers whose saved preferences match the location or category filter.' : 'New customer accounts created over time.'}
      scope={scope}
      section={section}
      className={className}
      isEmpty={report?.total === 0}
      emptyTitle="No new customers in this range"
      emptyMessage="Try a longer date range or clear the location and category filters."
      headerExtra={
        report && (
          <div className="flex flex-wrap items-end gap-x-8 gap-y-2">
            <Stat label="New customers" value={formatNumber(report.total)} note={<ChangeBadge change={changeOf(report.total, report.previous_total)} />} />
            <Stat label="Previous period" value={formatNumber(report.previous_total)} />
          </div>
        )
      }
      table={() => (
        <SimpleTable
          caption="Customer registrations"
          columns={[
            { key: 'label', label: 'Period' },
            { key: 'customers', label: 'New customers', align: 'right', render: (row) => formatNumber(row.customers) },
          ]}
          rows={series.map((row) => ({ ...row, key: row.key }))}
        />
      )}
    >
      {() => (
        <div className="h-[240px]">
          <ResponsiveContainer width="100%" height="100%">
            <AreaChart data={series} margin={{ top: 8, right: 8, bottom: 0, left: -16 }}>
              <defs>
                <linearGradient id="registrations-fill" x1="0" y1="0" x2="0" y2="1">
                  <stop offset="0%" stopColor={BRAND} stopOpacity={0.22} />
                  <stop offset="100%" stopColor={BRAND} stopOpacity={0.02} />
                </linearGradient>
              </defs>
              <CartesianGrid vertical={false} stroke={GRID} />
              <XAxis dataKey="tick" {...axisProps} minTickGap={16} />
              <YAxis {...axisProps} allowDecimals={false} axisLine={false} width={48} />
              <Tooltip cursor={{ stroke: BRAND, strokeOpacity: 0.3 }} content={<ChartTooltip />} />
              <Area
                type="monotone"
                dataKey="customers"
                name="new customers"
                stroke={BRAND}
                strokeWidth={2}
                fill="url(#registrations-fill)"
                dot={series.length <= 31 ? { r: 3, fill: BRAND, stroke: '#fff', strokeWidth: 2 } : false}
                activeDot={{ r: 5, fill: BRAND, stroke: '#fff', strokeWidth: 2 }}
                {...ANIMATION}
              />
            </AreaChart>
          </ResponsiveContainer>
        </div>
      )}
    </ChartPanel>
  );
}

export default memo(CustomerRegistrationChart);
