import { memo, useState } from 'react';
import { Bar, BarChart, LabelList, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { useAnalyticsSection } from '../../hooks/useAnalyticsSection';
import { analyticsApi } from '../../lib/analyticsApi';
import { cn } from '../../lib/cn';
import { formatPrice } from '../../lib/restaurants';
import ChartPanel from './ChartPanel';
import { ChartTooltip, SimpleTable, Stat } from './ChartParts';
import { ANIMATION, axisProps, BRAND, formatNumber, formatPercent } from './chartTheme';

const ROW_HEIGHT = 34;

const VIEWS = {
  recommended: { label: 'Most recommended', key: 'recommended_dishes', unit: 'times recommended' },
  clicked: { label: 'Most opened', key: 'clicked_dishes', unit: 'dish opens' },
};

function emptyMessage(view, stats) {
  if (view === 'clicked') return 'No customer opened a dish in this range.';
  if (stats.lists_generated > 0 && stats.lists_with_dish_data === 0) {
    return `${formatNumber(stats.lists_generated)} recommendation ${stats.lists_generated === 1 ? 'list was' : 'lists were'} shown in this range, but before dish tracking was added they only recorded restaurants. New lists record their dishes.`;
  }
  return 'No recommendations with dishes were shown in this range.';
}

/** The dishes DineAI recommends most, and the dishes customers open most (D). */
function PopularRecommendationsChart({ params, scope, className }) {
  const [view, setView] = useState('recommended');
  const section = useAnalyticsSection(analyticsApi.recommendations, params);
  const report = section.data?.data;
  const config = VIEWS[view];
  const rows = report?.[config.key] ?? [];

  return (
    <ChartPanel
      title="Popular food recommendations"
      description="Dishes listed under recommended restaurants, and the dishes customers opened."
      scope={scope}
      section={section}
      className={className}
      isEmpty={rows.length === 0}
      emptyTitle={view === 'recommended' ? 'No dish recommendations yet' : 'No dish opens yet'}
      emptyMessage={report ? emptyMessage(view, report.stats) : undefined}
      headerExtra={
        report && (
          <div className="space-y-4">
            <div className="grid grid-cols-2 gap-4 sm:grid-cols-4">
              <Stat label="Lists generated" value={formatNumber(report.stats.lists_generated)} />
              <Stat label="Restaurants shown" value={formatNumber(report.stats.restaurants_shown)} />
              <Stat label="Recommendation clicks" value={formatNumber(report.stats.clicks)} />
              <Stat label="Click-through rate" value={formatPercent(report.stats.click_through_rate)} />
            </div>
            <div role="tablist" aria-label="Dish ranking" className="flex gap-1 rounded-lg bg-canvas p-0.5 sm:inline-flex">
              {Object.entries(VIEWS).map(([value, option]) => (
                <button
                  key={value}
                  type="button"
                  role="tab"
                  aria-selected={view === value}
                  onClick={() => setView(value)}
                  className={cn('h-8 flex-1 rounded-md px-3 text-[12px] font-semibold whitespace-nowrap',view === value ? 'bg-white text-forest shadow-sm' : 'text-muted hover:text-ink')}
                >
                  {option.label}
                </button>
              ))}
            </div>
          </div>
        )
      }
      table={() => (
        <SimpleTable
          caption={config.label}
          columns={[
            { key: 'name', label: 'Dish' },
            { key: 'restaurant', label: 'Restaurant' },
            { key: 'category', label: 'Category', render: (row) => row.category ?? '—' },
            { key: 'price', label: 'Price', align: 'right', render: (row) => formatPrice(row.price) },
            { key: 'value', label: view === 'recommended' ? 'Recommended' : 'Opens', align: 'right' },
          ]}
          rows={rows.map((row) => ({ ...row, key: row.id }))}
        />
      )}
    >
      {() => (
        <>
          <div style={{ height: rows.length * ROW_HEIGHT + 16 }}>
            <ResponsiveContainer width="100%" height="100%">
              <BarChart data={rows} layout="vertical" margin={{ top: 0, right: 40, bottom: 0, left: 0 }} barCategoryGap={8}>
                <XAxis type="number" hide domain={[0, 'dataMax']} allowDecimals={false} />
                <YAxis type="category" dataKey="name" {...axisProps} axisLine={false} width={140} tick={{ ...axisProps.tick, fill: '#1f2b25' }} />
                <Tooltip
                  cursor={{ fill: '#f5f7f4' }}
                  content={
                    <ChartTooltip
                      title={(row) => `${row.name} · ${row.restaurant ?? 'Unknown restaurant'}`}
                      rows={(row) => [{ key: 'value', name: `${config.unit} · ${formatPrice(row.price)}`, value: row.value, color: BRAND }]}
                    />
                  }
                />
                <Bar dataKey="value" fill={BRAND} radius={[0, 4, 4, 0]} maxBarSize={18} {...ANIMATION}>
                  <LabelList dataKey="value" position="right" style={{ fill: '#1f2b25', fontSize: 12, fontWeight: 600 }} />
                </Bar>
              </BarChart>
            </ResponsiveContainer>
          </div>
          {view === 'recommended' && report.stats.lists_with_dish_data < report.stats.lists_generated && (
            <p className="mt-3 text-[12px] text-muted">
              Based on {formatNumber(report.stats.lists_with_dish_data)} of {formatNumber(report.stats.lists_generated)} lists; older lists didn’t record dishes.
            </p>
          )}
        </>
      )}
    </ChartPanel>
  );
}

export default memo(PopularRecommendationsChart);
