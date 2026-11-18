import { cn } from '../../lib/cn';
import { ArrowUpIcon } from '../ui/Icons';
import { formatNumber, formatPercent } from './chartTheme';

/**
 * Recharts tooltip body. Values lead (bold), series names follow, each keyed with a
 * short stroke of its colour. Pass `rows` to override what's listed.
 */
export function ChartTooltip({ active, payload, label, title, formatValue = formatNumber, rows }) {
  if (!active || !payload?.length) return null;
  const point = payload[0].payload;
  const items = rows ? rows(point) : payload.map((entry) => ({ key: entry.dataKey, name: entry.name, value: entry.value, color: entry.color ?? entry.fill }));

  return (
    <div className="min-w-[160px] rounded-xl border border-line bg-white px-3.5 py-2.5 text-[12px] shadow-lg shadow-ink/10">
      <p className="mb-1.5 font-semibold text-ink">{title ? title(point) : (point.label ?? label)}</p>
      <ul className="space-y-1">
        {items.map((item) => (
          <li key={item.key ?? item.name} className="flex items-center gap-2">
            {item.color && <span className="h-0.5 w-3 shrink-0 rounded-full" style={{ backgroundColor: item.color }} aria-hidden="true" />}
            <span className="font-semibold text-ink tabular-nums">{item.formatted ?? formatValue(item.value)}</span>
            <span className="text-muted">{item.name}</span>
          </li>
        ))}
      </ul>
    </div>
  );
}

/**
 * "▲ 12% vs previous period". Direction is shown with an arrow and words, not colour alone.
 * `change` is null when the previous period had nothing to compare with.
 */
export function ChangeBadge({ change, previousLabel = 'previous period', positiveIsGood = true, className }) {
  if (change == null) {
    return <span className={cn('text-[12px] text-muted', className)}>No earlier data to compare</span>;
  }

  const direction = change > 0 ? 'up' : change < 0 ? 'down' : 'flat';
  const good = direction === 'flat' ? null : (direction === 'up') === positiveIsGood;

  return (
    <span className={cn('inline-flex items-center gap-1.5 text-[12px] text-muted', className)}>
      <span
        className={cn(
          'inline-flex h-[22px] items-center gap-0.5 rounded-full px-2 font-semibold',
          good === true && 'bg-mint text-forest',
          good === false && 'bg-danger-soft text-danger',
          good === null && 'bg-canvas text-muted',
        )}
      >
        {direction !== 'flat' && <ArrowUpIcon size={12} className={cn(direction === 'down' && 'rotate-180')} />}
        <span className="sr-only">{direction === 'up' ? 'Up' : direction === 'down' ? 'Down' : 'No change'}</span>
        {formatPercent(Math.abs(change))}
      </span>
      vs {previousLabel}
    </span>
  );
}

/** HTML legend; swatch shape mirrors the mark (line for lines, square for bars). */
export function Legend({ items, shape = 'square', onToggle, hidden = [] }) {
  return (
    <ul className="flex flex-wrap gap-x-4 gap-y-2 text-[12px]">
      {items.map((item) => {
        const isHidden = hidden.includes(item.key);
        const swatch = <span className={cn('shrink-0', shape === 'line' ? 'h-0.5 w-3.5 rounded-full' : 'size-2.5 rounded-[3px]')} style={{ backgroundColor: item.color }} aria-hidden="true" />;
        const content = (
          <>
            {swatch}
            <span className={cn('text-ink', isHidden && 'text-muted line-through')}>{item.label}</span>
            {item.value != null && <span className="font-semibold text-ink tabular-nums">{item.value}</span>}
          </>
        );

        return (
          <li key={item.key}>
            {onToggle ? (
              <button type="button" aria-pressed={!isHidden} onClick={() => onToggle(item.key)} className="inline-flex items-center gap-1.5 rounded-md px-1 py-0.5 hover:bg-canvas">
                {content}
              </button>
            ) : (
              <span className="inline-flex items-center gap-1.5">{content}</span>
            )}
          </li>
        );
      })}
    </ul>
  );
}

/** Small headline figure inside a panel. */
export function Stat({ label, value, note }) {
  return (
    <div className="min-w-0">
      <p className="text-[12px] text-muted">{label}</p>
      <p className="mt-0.5 text-[20px] leading-tight font-bold tracking-tight">{value}</p>
      {note && <div className="mt-0.5">{note}</div>}
    </div>
  );
}

/** Plain table used by every panel's table view. */
export function SimpleTable({ columns, rows, caption }) {
  return (
    <table className="w-full text-left text-[13px]">
      {caption && <caption className="sr-only">{caption}</caption>}
      <thead>
        <tr className="border-b border-line text-[11px] tracking-wide text-muted uppercase">
          {columns.map((column) => (
            <th key={column.key} scope="col" className={cn('py-2 pr-3 font-semibold', column.align === 'right' && 'text-right')}>
              {column.label}
            </th>
          ))}
        </tr>
      </thead>
      <tbody className="divide-y divide-line">
        {rows.map((row, index) => (
          <tr key={row.key ?? index}>
            {columns.map((column) => (
              <td key={column.key} className={cn('py-2 pr-3', column.align === 'right' && 'text-right tabular-nums')}>
                {column.render ? column.render(row) : row[column.key]}
              </td>
            ))}
          </tr>
        ))}
      </tbody>
    </table>
  );
}
