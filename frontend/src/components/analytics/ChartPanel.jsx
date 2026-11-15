import { useState } from 'react';
import { describeApiError } from '../../lib/api';
import { cn } from '../../lib/cn';
import Card from '../ui/Card';
import { ChartIcon, ClockIcon, ListIcon, ResetIcon } from '../ui/Icons';

/**
 * Card around one dashboard section: title, what it's scoped to, a chart/table switch,
 * and the loading, error and empty states.
 *
 * - First load shows a placeholder of the chart's height (no layout jump when data lands).
 * - Refetches keep the previous chart, dimmed, until the new data arrives.
 * - `table` renders the same numbers as an accessible table.
 */
export default function ChartPanel({
  title,
  description,
  scope,
  section,
  isEmpty = false,
  emptyTitle = 'No data yet',
  emptyMessage,
  headerExtra,
  table,
  height = 260,
  className,
  children,
}) {
  const [view, setView] = useState('chart');
  const { data, error, isLoading, reload } = section;
  const hasData = data != null;

  return (
    <Card as="section" aria-busy={isLoading} className={cn('flex min-w-0 flex-col p-5 shadow-sm shadow-ink/[0.03] sm:p-6', className)}>
      <header className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
        <div className="min-w-0">
          <h2 className="text-[17px] leading-tight font-bold tracking-tight">{title}</h2>
          {description && <p className="mt-1 text-[13px] text-muted">{description}</p>}
        </div>
        <div className="flex items-center gap-2">
          {scope && (
            <span className="inline-flex h-7 items-center gap-1.5 rounded-full bg-canvas px-2.5 text-[11px] font-semibold whitespace-nowrap text-muted">
              <ClockIcon size={12} />
              {scope}
            </span>
          )}
          {table && hasData && !isEmpty && (
            <div role="group" aria-label={`${title} view`} className="flex rounded-full bg-canvas p-0.5">
              {[
                { value: 'chart', label: 'Chart view', Icon: ChartIcon },
                { value: 'table', label: 'Table view', Icon: ListIcon },
              ].map(({ value, label, Icon }) => (
                <button
                  key={value}
                  type="button"
                  aria-pressed={view === value}
                  aria-label={label}
                  title={label}
                  onClick={() => setView(value)}
                  className={cn('flex size-7 items-center justify-center rounded-full transition-colors', view === value ? 'bg-white text-forest shadow-sm' : 'text-muted hover:text-forest')}
                >
                  <Icon size={14} />
                </button>
              ))}
            </div>
          )}
        </div>
      </header>

      {headerExtra && hasData && !error && <div className="mt-4">{headerExtra}</div>}

      <div className="mt-5 flex-1">
        {error ? (
          <div className="flex flex-col items-center justify-center rounded-xl border border-dashed border-danger/30 bg-danger-soft/50 px-6 text-center" style={{ minHeight: height }}>
            <p className="font-semibold text-danger">Couldn’t load this section</p>
            <p className="mt-1 max-w-sm text-[13px] text-muted">{describeApiError(error).message}</p>
            <button
              type="button"
              onClick={reload}
              className="mt-4 inline-flex h-9 items-center gap-1.5 rounded-lg border border-forest bg-white px-4 text-[13px] font-semibold text-forest hover:bg-mint"
            >
              <ResetIcon size={14} /> Try again
            </button>
          </div>
        ) : !hasData ? (
          <div className="flex animate-pulse items-end gap-2 rounded-xl bg-canvas p-4" style={{ height }} aria-label="Loading">
            {[40, 65, 50, 80, 60, 72, 45].map((bar, index) => (
              <span key={index} className="flex-1 rounded-t-md bg-line/70" style={{ height: `${bar}%` }} />
            ))}
          </div>
        ) : isEmpty ? (
          <div className="flex flex-col items-center justify-center rounded-xl border border-dashed border-line px-6 text-center" style={{ minHeight: height }}>
            <span className="flex size-11 items-center justify-center rounded-full bg-mint text-forest">
              <ChartIcon size={20} />
            </span>
            <p className="mt-3 font-semibold">{emptyTitle}</p>
            {emptyMessage && <p className="mt-1 max-w-sm text-[13px] text-muted">{emptyMessage}</p>}
          </div>
        ) : (
          <div className={cn('transition-opacity', isLoading && 'pointer-events-none opacity-50')}>{view === 'table' && table ? <div className="overflow-x-auto">{table(data)}</div> : children(data)}</div>
        )}
      </div>
    </Card>
  );
}
