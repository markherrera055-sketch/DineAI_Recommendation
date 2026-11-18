import { useId, useState } from 'react';
import { cn } from '../../lib/cn';

/**
 * Single-series column chart (one hue, so no legend; the card title names the series).
 * Thin columns with rounded tops, a 2px gap, a hover/focus tooltip per column, and a
 * table view for screen readers and anyone who prefers numbers.
 *
 * @param {{ data: {label: string, value: number, tick?: string}[], unit: string, height?: number }} props
 */
export default function BarChart({ data, unit, height = 180, className }) {
  const [active, setActive] = useState(null);
  const tableId = useId();
  const max = Math.max(1, ...data.map((point) => point.value));
  const total = data.reduce((sum, point) => sum + point.value, 0);
  const tickEvery = Math.ceil(data.length / 7);

  return (
    <figure className={cn('relative', className)}>
      <div className="flex items-end gap-[2px] border-b border-line" style={{ height }} aria-describedby={tableId} role="img" aria-label={`${total} ${unit} in total`}>
        {data.map((point, index) => (
          <button
            key={point.label}
            type="button"
            tabIndex={0}
            onMouseEnter={() => setActive(index)}
            onMouseLeave={() => setActive(null)}
            onFocus={() => setActive(index)}
            onBlur={() => setActive(null)}
            aria-label={`${point.label}: ${point.value} ${unit}`}
            className="group flex h-full min-w-0 flex-1 items-end focus:outline-none"
          >
            <span
              className={cn('block w-full rounded-t-[4px] transition-colors', point.value === 0 ? 'bg-line' : active === index ? 'bg-forest-deep' : 'bg-forest')}
              style={{ height: point.value === 0 ? 2 : `${Math.max((point.value / max) * 100, 3)}%` }}
            />
          </button>
        ))}
      </div>
      <div className="mt-1.5 flex gap-[2px] text-[11px] text-muted" aria-hidden="true">
        {data.map((point, index) => (
          <span key={point.label} className="min-w-0 flex-1 truncate text-center">
            {index % tickEvery === 0 ? (point.tick ?? point.label) : ''}
          </span>
        ))}
      </div>
      {active != null && (
        <div
          role="status"
          className="pointer-events-none absolute -top-2 z-10 -translate-x-1/2 -translate-y-full rounded-lg bg-ink px-2.5 py-1.5 text-[12px] whitespace-nowrap text-white shadow-md"
          style={{ left: `${((active + 0.5) / data.length) * 100}%` }}
        >
          <span className="font-semibold">{data[active].value}</span> {unit} · {data[active].label}
        </div>
      )}
      <details className="mt-2 text-[12px] text-muted">
        <summary className="cursor-pointer">Show as table</summary>
        <table id={tableId} className="mt-2 w-full max-w-sm text-left">
          <thead>
            <tr>
              <th className="py-1 font-semibold">Date</th>
              <th className="py-1 text-right font-semibold capitalize">{unit}</th>
            </tr>
          </thead>
          <tbody>
            {data.map((point) => (
              <tr key={point.label} className="border-t border-line">
                <td className="py-1">{point.label}</td>
                <td className="py-1 text-right text-ink">{point.value}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </details>
    </figure>
  );
}

/** Ranked horizontal bars in one hue, value labels in ink. */
export function RankedBars({ items, unit, emptyMessage = 'No data yet.', formatValue = (value) => value }) {
  if (items.length === 0) return <p className="text-sm text-muted">{emptyMessage}</p>;
  const max = Math.max(1, ...items.map((item) => item.value));

  return (
    <ol className="space-y-3">
      {items.map((item) => (
        <li key={item.key ?? item.label}>
          <div className="flex items-baseline justify-between gap-3 text-sm">
            <span className="min-w-0 truncate font-medium">
              {item.label}
              {item.sublabel && <span className="ml-1.5 text-[12px] font-normal text-muted">{item.sublabel}</span>}
            </span>
            <span className="shrink-0 text-[13px] text-ink">
              {formatValue(item.value)} <span className="text-muted">{unit}</span>
            </span>
          </div>
          <div className="mt-1 h-2 overflow-hidden rounded-full bg-mint" title={`${item.label}: ${formatValue(item.value)} ${unit}`}>
            <div className="h-full rounded-full bg-forest" style={{ width: `${Math.max((item.value / max) * 100, item.value > 0 ? 3 : 0)}%` }} />
          </div>
        </li>
      ))}
    </ol>
  );
}
