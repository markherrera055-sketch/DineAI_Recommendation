import { memo } from 'react';
import { useApiData } from '../../hooks/useApiData';
import { daysBetween, INTERVALS, MAX_DAILY_DAYS, RANGE_PRESETS, today } from '../../lib/analyticsFilters';
import { cn } from '../../lib/cn';
import { SECOND_DISTRICT_MUNICIPALITIES } from '../../lib/municipalities';
import { ResetIcon } from '../ui/Icons';
import { formatRange } from './chartTheme';

const selectClasses = 'h-9 rounded-lg border border-line bg-white pr-8 pl-3 text-[13px] text-ink focus:border-forest focus:outline-none';
const dateClasses = 'h-9 rounded-lg border border-line bg-white px-2.5 text-[13px] text-ink focus:border-forest focus:outline-none';

function Segmented({ label, options, value, onChange, isDisabled = () => false }) {
  return (
    <div role="radiogroup" aria-label={label} className="flex shrink-0 rounded-lg bg-canvas p-0.5">
      {options.map((option) => {
        const disabled = isDisabled(option.value);
        return (
          <button
            key={option.value}
            type="button"
            role="radio"
            aria-checked={value === option.value}
            disabled={disabled}
            title={option.title ?? option.label}
            onClick={() => onChange(option.value)}
            className={cn(
              'h-8 rounded-md px-2.5 text-[12px] font-semibold whitespace-nowrap transition-colors disabled:cursor-not-allowed disabled:opacity-40',
              value === option.value ? 'bg-white text-forest shadow-sm' : 'text-muted hover:text-ink',
            )}
          >
            {option.short ?? option.label}
          </button>
        );
      })}
    </div>
  );
}

/**
 * The one filter row above the dashboard. Every chart, card and the ranking table
 * re-query Laravel with these values; nothing reloads the page.
 */
function DashboardFilters({ filters, onChange, onReset, isFiltered }) {
  const { data: categories } = useApiData('/api/food-categories');
  const days = daysBetween(filters.from, filters.to);
  const maxDate = today();

  const setRange = (range) => onChange({ range, interval: null, from: null, to: null });
  const setCustomDate = (key, value) => {
    if (!value) return;
    onChange({ range: 'custom', from: filters.from, to: filters.to, [key]: value, interval: filters.interval });
  };

  return (
    <section aria-label="Dashboard filters" className="rounded-2xl border border-line bg-white p-3 shadow-sm shadow-ink/[0.03] sm:p-4">
      <div className="flex flex-wrap items-center gap-x-3 gap-y-3">
        <Segmented
          label="Date range"
          options={[...RANGE_PRESETS.map((preset) => ({ ...preset, title: `Last ${preset.label}` })), { value: 'custom', label: 'Custom range', short: 'Custom' }]}
          value={filters.range}
          onChange={(range) => (range === 'custom' ? onChange({ range: 'custom', from: filters.from, to: filters.to, interval: filters.interval }) : setRange(range))}
        />

        {filters.range === 'custom' && (
          <div className="flex items-center gap-1.5">
            <label className="sr-only" htmlFor="analytics-from">
              Start date
            </label>
            <input id="analytics-from" type="date" className={dateClasses} value={filters.from} max={filters.to} onChange={(event) => setCustomDate('from', event.target.value)} />
            <span className="text-[12px] text-muted">to</span>
            <label className="sr-only" htmlFor="analytics-to">
              End date
            </label>
            <input id="analytics-to" type="date" className={dateClasses} value={filters.to} min={filters.from} max={maxDate} onChange={(event) => setCustomDate('to', event.target.value)} />
          </div>
        )}

        <Segmented
          label="Group by"
          options={INTERVALS}
          value={filters.interval}
          onChange={(interval) => onChange({ interval })}
          isDisabled={(interval) => interval === 'day' && days > MAX_DAILY_DAYS}
        />

        <div className="flex flex-wrap items-center gap-2 lg:ml-auto">
          <label className="sr-only" htmlFor="analytics-municipality">
            Municipality
          </label>
          <select id="analytics-municipality" className={selectClasses} value={filters.municipality} onChange={(event) => onChange({ municipality: event.target.value })}>
            <option value="">All municipalities</option>
            {SECOND_DISTRICT_MUNICIPALITIES.map((municipality) => (
              <option key={municipality.value} value={municipality.value}>
                {municipality.label}
              </option>
            ))}
          </select>

          <label className="sr-only" htmlFor="analytics-category">
            Food category
          </label>
          <select id="analytics-category" className={selectClasses} value={filters.category} onChange={(event) => onChange({ category: event.target.value })}>
            <option value="">All food categories</option>
            {(categories?.data ?? []).map((category) => (
              <option key={category.id} value={String(category.id)}>
                {category.name}
              </option>
            ))}
          </select>

          {isFiltered && (
            <button type="button" onClick={onReset} className="inline-flex h-9 items-center gap-1.5 rounded-lg px-2.5 text-[13px] font-semibold text-forest hover:bg-mint">
              <ResetIcon size={14} /> Reset
            </button>
          )}
        </div>
      </div>
      <p className="mt-2.5 px-0.5 text-[12px] text-muted" aria-live="polite">
        Showing <span className="font-semibold text-ink">{formatRange(filters.from, filters.to)}</span> ({days} {days === 1 ? 'day' : 'days'}, Philippine time)
        {filters.municipality && (
          <>
            {' '}
            · <span className="font-semibold text-ink">{SECOND_DISTRICT_MUNICIPALITIES.find((item) => item.value === filters.municipality)?.label}</span>
          </>
        )}
        {filters.category && (
          <>
            {' '}
            · <span className="font-semibold text-ink">{categories?.data?.find((item) => String(item.id) === filters.category)?.name ?? 'Selected category'}</span>
          </>
        )}
      </p>
    </section>
  );
}

export default memo(DashboardFilters);
