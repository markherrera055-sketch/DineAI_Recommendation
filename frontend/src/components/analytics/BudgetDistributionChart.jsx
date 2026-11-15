import { memo } from 'react';
import { Bar, BarChart, CartesianGrid, LabelList, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { useAnalyticsSection } from '../../hooks/useAnalyticsSection';
import { analyticsApi } from '../../lib/analyticsApi';
import ChartPanel from './ChartPanel';
import { ChartTooltip, SimpleTable, Stat } from './ChartParts';
import { ANIMATION, axisProps, BRAND, formatNumber, formatPercent, GRID } from './chartTheme';

/** How much customers usually spend per meal, from their saved preferences (F). */
function BudgetDistributionChart({ params, className }) {
  const section = useAnalyticsSection(analyticsApi.budgets, params);
  const report = section.data?.data;

  return (
    <ChartPanel
      title="Customer budget distribution"
      description="Usual spending per meal, chosen by customers during personalization."
      scope="Current"
      section={section}
      className={className}
      isEmpty={report?.total === 0}
      emptyTitle="No budget preferences yet"
      emptyMessage="No personalized customers match these filters yet."
      headerExtra={
        report && (
          <div className="flex flex-wrap gap-x-8 gap-y-2">
            <Stat label="Most common budget" value={report.most_common ?? '—'} />
            <Stat label="Customers counted" value={formatNumber(report.total)} />
          </div>
        )
      }
      table={(data) => (
        <SimpleTable
          caption="Customer budget distribution"
          columns={[
            { key: 'label', label: 'Budget per meal' },
            { key: 'customers', label: 'Customers', align: 'right' },
            { key: 'share', label: 'Share', align: 'right', render: (row) => formatPercent(row.share) },
          ]}
          rows={data.data.ranges.map((row) => ({ ...row, key: row.value }))}
        />
      )}
    >
      {(data) => (
        <div className="h-[240px]">
          <ResponsiveContainer width="100%" height="100%">
            <BarChart data={data.data.ranges} margin={{ top: 24, right: 4, bottom: 0, left: -16 }} barCategoryGap="28%">
              <CartesianGrid vertical={false} stroke={GRID} />
              <XAxis dataKey="label" {...axisProps} interval={0} tick={{ ...axisProps.tick, fontSize: 11 }} />
              <YAxis {...axisProps} allowDecimals={false} axisLine={false} width={48} />
              <Tooltip
                cursor={{ fill: '#f5f7f4' }}
                content={<ChartTooltip rows={(row) => [{ key: 'customers', name: `customers · ${formatPercent(row.share)}`, value: row.customers, color: BRAND }]} />}
              />
              <Bar dataKey="customers" fill={BRAND} radius={[4, 4, 0, 0]} maxBarSize={44} {...ANIMATION}>
                <LabelList dataKey="share" position="top" formatter={(share) => (share > 0 ? formatPercent(share) : '')} style={{ fill: '#1f2b25', fontSize: 12, fontWeight: 600 }} />
              </Bar>
            </BarChart>
          </ResponsiveContainer>
        </div>
      )}
    </ChartPanel>
  );
}

export default memo(BudgetDistributionChart);
