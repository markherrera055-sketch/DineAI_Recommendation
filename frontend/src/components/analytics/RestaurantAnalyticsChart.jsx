import { memo } from 'react';
import { Bar, BarChart, CartesianGrid, Cell, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { useAnalyticsSection } from '../../hooks/useAnalyticsSection';
import { analyticsApi } from '../../lib/analyticsApi';
import ChartPanel from './ChartPanel';
import { ChartTooltip, Legend, SimpleTable } from './ChartParts';
import { ANIMATION, axisProps, formatNumber, GRID, SERIES } from './chartTheme';

const RESTAURANTS = SERIES[0];
const DEMAND = SERIES[1];

/**
 * Restaurants per 2nd District municipality (B), beside how many customers prefer eating
 * there, so supply and demand can be compared on one count axis.
 */
function RestaurantAnalyticsChart({ params, className }) {
  const section = useAnalyticsSection(analyticsApi.restaurants, params);
  const report = section.data?.data;
  const highlight = report?.highlight;
  const opacity = (row) => (highlight && row.municipality !== highlight ? 0.3 : 1);
  const highlighted = report?.municipalities.find((row) => row.municipality === highlight);
  // With a municipality selected, the legend counts that municipality (matching the summary
  // cards); the other bars stay visible, dimmed, for comparison.
  const legendCount = (key) =>
    highlighted ? `${formatNumber(highlighted[key])} in ${highlighted.label}` : key === 'restaurants' ? formatNumber(report.total_restaurants) : null;

  return (
    <ChartPanel
      title="Restaurants by municipality"
      description="Restaurant distribution across the 2nd District, with customer demand by preferred location."
      scope="Current"
      section={section}
      className={className}
      isEmpty={report != null && report.total_restaurants === 0 && report.municipalities.every((row) => row.customers_preferring === 0)}
      emptyTitle="No restaurants match"
      emptyMessage="No restaurants or customer preferences match the selected food category."
      headerExtra={
        report && (
          <Legend
            items={[
              { key: 'restaurants', label: 'Restaurants', color: RESTAURANTS, value: legendCount('restaurants') },
              { key: 'demand', label: 'Customers preferring', color: DEMAND, value: legendCount('customers_preferring') },
            ]}
          />
        )
      }
      table={(data) => (
        <SimpleTable
          caption="Restaurants by municipality"
          columns={[
            { key: 'label', label: 'Municipality' },
            { key: 'restaurants', label: 'Restaurants', align: 'right' },
            { key: 'active_restaurants', label: 'Active', align: 'right' },
            { key: 'customers_preferring', label: 'Customers preferring', align: 'right' },
          ]}
          rows={data.data.municipalities.map((row) => ({ ...row, key: row.municipality }))}
        />
      )}
    >
      {(data) => (
        <>
          <div className="h-[240px]">
            <ResponsiveContainer width="100%" height="100%">
              <BarChart data={data.data.municipalities} margin={{ top: 8, right: 4, bottom: 0, left: -16 }} barGap={2} barCategoryGap="22%">
                <CartesianGrid vertical={false} stroke={GRID} />
                <XAxis dataKey="label" {...axisProps} interval={0} tick={{ ...axisProps.tick, fontSize: 11 }} />
                <YAxis {...axisProps} allowDecimals={false} axisLine={false} width={48} />
                <Tooltip
                  cursor={{ fill: '#f5f7f4' }}
                  content={
                    <ChartTooltip
                      rows={(row) => [
                        { key: 'restaurants', name: `restaurants (${row.active_restaurants} active)`, value: row.restaurants, color: RESTAURANTS },
                        { key: 'demand', name: 'customers prefer eating here', value: row.customers_preferring, color: DEMAND },
                      ]}
                    />
                  }
                />
                <Bar dataKey="restaurants" name="Restaurants" fill={RESTAURANTS} radius={[4, 4, 0, 0]} maxBarSize={28} {...ANIMATION}>
                  {data.data.municipalities.map((row) => (
                    <Cell key={row.municipality} fillOpacity={opacity(row)} />
                  ))}
                </Bar>
                <Bar dataKey="customers_preferring" name="Customers preferring" fill={DEMAND} radius={[4, 4, 0, 0]} maxBarSize={28} {...ANIMATION}>
                  {data.data.municipalities.map((row) => (
                    <Cell key={row.municipality} fillOpacity={opacity(row)} />
                  ))}
                </Bar>
              </BarChart>
            </ResponsiveContainer>
          </div>
          {data.data.customers_without_location > 0 && (
            <p className="mt-3 text-[12px] text-muted">
              {formatNumber(data.data.customers_without_location)} {data.data.customers_without_location === 1 ? 'customer has' : 'customers have'} no preferred municipality (“anywhere”).
            </p>
          )}
        </>
      )}
    </ChartPanel>
  );
}

export default memo(RestaurantAnalyticsChart);
