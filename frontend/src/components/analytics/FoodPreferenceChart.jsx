import { memo } from 'react';
import { Bar, BarChart, Cell, LabelList, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { useAnalyticsSection } from '../../hooks/useAnalyticsSection';
import { analyticsApi } from '../../lib/analyticsApi';
import ChartPanel from './ChartPanel';
import { ChartTooltip, SimpleTable } from './ChartParts';
import { ANIMATION, axisProps, BRAND, DIMMED, formatNumber, formatPercent } from './chartTheme';

const ROW_HEIGHT = 32;

/**
 * Food categories customers chose during personalization (C), as ranked bars: with a
 * dozen categories, bars on one baseline compare far more accurately than donut slices.
 * Each bar shows the share of personalized customers who picked that category.
 */
function FoodPreferenceChart({ params, className }) {
  const section = useAnalyticsSection(analyticsApi.foodPreferences, params);
  const report = section.data?.data;
  const rows = (report?.categories ?? []).filter((category) => category.value > 0 || category.id === report.highlight);

  return (
    <ChartPanel
      title="Food category preferences"
      description={
        report
          ? `Share of ${formatNumber(report.customers_with_preferences)} personalized ${report.customers_with_preferences === 1 ? 'customer' : 'customers'} who chose each category. Customers can pick several.`
          : 'Categories customers chose during personalization.'
      }
      scope="Current"
      section={section}
      className={className}
      isEmpty={rows.length === 0}
      emptyTitle="No food preferences yet"
      emptyMessage="Customers choose favourite categories when they personalize DineAI. None match these filters yet."
      table={(data) => (
        <SimpleTable
          caption="Food category preferences"
          columns={[
            { key: 'name', label: 'Category' },
            { key: 'value', label: 'Customers', align: 'right' },
            { key: 'share', label: 'Share', align: 'right', render: (row) => formatPercent(row.share) },
          ]}
          rows={data.data.categories.map((row) => ({ ...row, key: row.id }))}
        />
      )}
    >
      {() => (
        <div style={{ height: rows.length * ROW_HEIGHT + 16 }}>
          <ResponsiveContainer width="100%" height="100%">
            <BarChart data={rows} layout="vertical" margin={{ top: 0, right: 56, bottom: 0, left: 0 }} barCategoryGap={6}>
              <XAxis type="number" hide domain={[0, 'dataMax']} />
              <YAxis type="category" dataKey="name" {...axisProps} axisLine={false} width={124} tick={{ ...axisProps.tick, fill: '#1f2b25' }} />
              <Tooltip
                cursor={{ fill: '#f5f7f4' }}
                content={<ChartTooltip rows={(row) => [{ key: 'customers', name: `customers · ${formatPercent(row.share)}`, value: row.value, color: BRAND }]} />}
              />
              <Bar dataKey="value" name="customers" radius={[0, 4, 4, 0]} maxBarSize={18} {...ANIMATION}>
                {rows.map((row) => (
                  <Cell key={row.id} fill={report.highlight && row.id !== report.highlight ? DIMMED : BRAND} />
                ))}
                <LabelList dataKey="share" position="right" formatter={(share) => formatPercent(share)} style={{ fill: '#1f2b25', fontSize: 12, fontWeight: 600 }} />
              </Bar>
            </BarChart>
          </ResponsiveContainer>
        </div>
      )}
    </ChartPanel>
  );
}

export default memo(FoodPreferenceChart);
