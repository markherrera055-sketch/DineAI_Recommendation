import { cn } from '../../lib/cn';
import Card from '../ui/Card';
import { Spinner } from '../ui/PageStates';

/** Keeps an "Actions" column visible at the right edge while a wide table scrolls. */
const STICKY_ACTIONS = 'sticky right-0 bg-white shadow-[-8px_0_12px_-10px_rgb(31_43_37/0.25)]';

/**
 * Card-wrapped table for admin lists. Wide tables scroll inside the card on small
 * screens, so the page itself never scrolls sideways.
 */
export function DataTable({ columns, isLoading, isEmpty, emptyMessage, children, footer }) {
  return (
    <Card className="overflow-hidden">
      <div className={cn('overflow-x-auto transition-opacity', isLoading && 'opacity-60')}>
        <table className="w-full min-w-[760px] text-left text-sm">
          <thead className="bg-canvas text-xs font-semibold tracking-wide text-muted uppercase">
            <tr>
              {columns.map((column) => (
                <th key={column} scope="col" className={cn('px-3 py-3 leading-snug', column === 'Actions' && cn(STICKY_ACTIONS, 'bg-canvas'))}>
                  {column}
                </th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-line">{children}</tbody>
        </table>
      </div>
      {isEmpty && !isLoading && <p className="px-4 py-12 text-center text-sm text-muted">{emptyMessage}</p>}
      {isEmpty && isLoading && (
        <div className="flex justify-center py-12">
          <Spinner />
        </div>
      )}
      {footer}
    </Card>
  );
}

export function Cell({ className, ...props }) {
  return <td {...props} className={cn('px-3 py-3.5 align-middle', className)} />;
}

/** The last, sticky cell of a row holding its action buttons. */
export function ActionsCell({ children }) {
  return (
    <td className={cn('px-3 py-3.5 align-middle', STICKY_ACTIONS)}>
      <div className="row-actions flex flex-col items-start gap-2">{children}</div>
    </td>
  );
}

/** Status tabs plus a search box, shared by the admin list pages. */
export function ListToolbar({ tabs, activeTab, onTab, search, onSearch, searchPlaceholder }) {
  return (
    <div className="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
      <div role="tablist" aria-label="Filter by status" className="flex flex-wrap gap-2">
        {tabs.map((tab) => (
          <button
            key={tab.value}
            type="button"
            role="tab"
            aria-selected={activeTab === tab.value}
            onClick={() => onTab(tab.value)}
            className={cn(
              'inline-flex h-9 items-center gap-1.5 rounded-full border px-3.5 text-[13px] font-medium transition-colors',
              activeTab === tab.value ? 'border-forest bg-forest text-white' : 'border-line bg-white text-ink hover:bg-mint',
            )}
          >
            {tab.label}
            {tab.count != null && (
              <span className={cn('rounded-full px-1.5 text-[11px]', activeTab === tab.value ? 'bg-white/20' : 'bg-mint text-forest')}>{tab.count}</span>
            )}
          </button>
        ))}
      </div>
      <input
        type="search"
        value={search}
        onChange={(event) => onSearch(event.target.value)}
        placeholder={searchPlaceholder}
        aria-label={searchPlaceholder}
        className="h-10 w-full rounded-lg border border-line bg-white px-3.5 text-sm focus:border-forest focus:outline-none md:w-72"
      />
    </div>
  );
}
