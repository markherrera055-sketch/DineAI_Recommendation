import { memo, useState } from 'react';
import { Link } from 'react-router';
import { useAnalyticsSection } from '../../hooks/useAnalyticsSection';
import { analyticsApi } from '../../lib/analyticsApi';
import { describeApiError } from '../../lib/api';
import { cn } from '../../lib/cn';
import Card from '../ui/Card';
import { ChevronDownIcon, ClockIcon, ResetIcon, StarIcon } from '../ui/Icons';
import Pagination from '../ui/Pagination';
import { formatNumber } from './chartTheme';

const PER_PAGE = 10;

const COLUMNS = [
  { key: 'engagement', label: 'Engagement', hint: 'Customer interactions in the range: views, dish opens, recommendation clicks, favorites and reviews.' },
  { key: 'rating', label: 'Avg rating', hint: 'Average of visible reviews posted in the range.' },
  { key: 'reviews', label: 'Reviews', hint: 'Visible reviews posted in the range.' },
  { key: 'favorites', label: 'Favorites', hint: 'Times customers saved the restaurant in the range.' },
  { key: 'recommendations', label: 'Recommended', hint: 'Times the restaurant appeared in recommendation lists in the range.' },
];

function SortHeader({ column, sort, direction, onSort }) {
  const active = sort === column.key;
  return (
    <th scope="col" aria-sort={active ? (direction === 'asc' ? 'ascending' : 'descending') : 'none'} className="px-3 py-3 text-right">
      <button
        type="button"
        title={column.hint}
        onClick={() => onSort(column.key)}
        className={cn('inline-flex items-center gap-1 text-xs font-semibold tracking-wide uppercase hover:text-forest', active ? 'text-forest' : 'text-muted')}
      >
        {column.label}
        <ChevronDownIcon size={12} className={cn('transition-transform', active ? 'opacity-100' : 'opacity-30', active && direction === 'asc' && 'rotate-180')} />
      </button>
    </th>
  );
}

/** Restaurants ranked by engagement or any other column (H). Sorted and paged by Laravel. */
function TopRestaurantsTable({ params, scope }) {
  const paramsKey = JSON.stringify(params);
  // Sorting and paging restart whenever the dashboard filters change.
  const [table, setTable] = useState({ key: paramsKey, sort: 'engagement', direction: 'desc', page: 1 });
  const current = table.key === paramsKey ? table : { ...table, key: paramsKey, page: 1 };
  const { data, error, isLoading, reload } = useAnalyticsSection(analyticsApi.topRestaurants, {
    ...params,
    sort: current.sort,
    direction: current.direction,
    page: current.page,
    per_page: PER_PAGE,
  });

  const onSort = (sort) =>
    setTable({ key: paramsKey, sort, page: 1, direction: current.sort === sort ? (current.direction === 'desc' ? 'asc' : 'desc') : sort === 'name' ? 'asc' : 'desc' });
  const rows = data?.data ?? [];
  const maxEngagement = Math.max(1, ...rows.map((row) => row.engagement));

  return (
    <Card as="section" aria-busy={isLoading} className="overflow-hidden shadow-sm shadow-ink/[0.03]">
      <header className="flex flex-wrap items-start justify-between gap-3 p-5 pb-4 sm:p-6 sm:pb-4">
        <div>
          <h2 className="text-[17px] leading-tight font-bold tracking-tight">Top performing restaurants</h2>
          <p className="mt-1 text-[13px] text-muted">Ranked by customer engagement. Select a column to sort by it.</p>
        </div>
        {scope && (
          <span className="inline-flex h-7 items-center gap-1.5 rounded-full bg-canvas px-2.5 text-[11px] font-semibold whitespace-nowrap text-muted">
            <ClockIcon size={12} />
            {scope}
          </span>
        )}
      </header>

      {error ? (
        <div className="flex flex-col items-center gap-3 px-6 py-12 text-center text-sm">
          <p className="font-semibold text-danger">Couldn’t load the ranking</p>
          <p className="text-muted">{describeApiError(error).message}</p>
          <button type="button" onClick={reload} className="inline-flex items-center gap-1.5 font-semibold text-forest hover:underline">
            <ResetIcon size={14} /> Try again
          </button>
        </div>
      ) : (
        <>
          <div className={cn('overflow-x-auto transition-opacity', isLoading && data && 'opacity-50')}>
            <table className="w-full min-w-[820px] text-left text-sm">
              <caption className="sr-only">Top performing restaurants</caption>
              <thead className="border-y border-line bg-canvas">
                <tr>
                  <th scope="col" className="w-12 px-3 py-3 text-xs font-semibold tracking-wide text-muted uppercase">
                    #
                  </th>
                  <th scope="col" aria-sort={current.sort === 'name' ? (current.direction === 'asc' ? 'ascending' : 'descending') : 'none'} className="px-3 py-3">
                    <button
                      type="button"
                      onClick={() => onSort('name')}
                      className={cn('inline-flex items-center gap-1 text-xs font-semibold tracking-wide uppercase hover:text-forest', current.sort === 'name' ? 'text-forest' : 'text-muted')}
                    >
                      Restaurant
                      <ChevronDownIcon size={12} className={cn(current.sort === 'name' ? 'opacity-100' : 'opacity-30', current.sort === 'name' && current.direction === 'asc' && 'rotate-180')} />
                    </button>
                  </th>
                  {COLUMNS.map((column) => (
                    <SortHeader key={column.key} column={column} sort={current.sort} direction={current.direction} onSort={onSort} />
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-line">
                {!data &&
                  Array.from({ length: 5 }, (_, index) => (
                    <tr key={index} className="animate-pulse">
                      <td colSpan={7} className="px-3 py-4">
                        <span className="block h-4 rounded bg-canvas" />
                      </td>
                    </tr>
                  ))}
                {rows.map((row) => (
                  <tr key={row.id} className="hover:bg-canvas/60">
                    <td className="px-3 py-3 font-semibold text-muted tabular-nums">{row.rank}</td>
                    <td className="px-3 py-3">
                      <Link to={`/admin/restaurants/${row.id}`} className="font-semibold text-ink hover:text-forest hover:underline">
                        {row.name}
                      </Link>
                      <p className="text-[12px] text-muted">
                        {row.municipality_label}
                        {!row.is_listed && <span className="ml-1.5 rounded-full bg-canvas px-1.5 py-0.5 text-[11px] font-semibold">Not listed</span>}
                      </p>
                    </td>
                    <td className="px-3 py-3 text-right">
                      <div className="flex items-center justify-end gap-2">
                        <span className="hidden h-1.5 w-16 overflow-hidden rounded-full bg-mint sm:block" aria-hidden="true">
                          <span className="block h-full rounded-full bg-forest" style={{ width: `${(row.engagement / maxEngagement) * 100}%` }} />
                        </span>
                        <span className="w-10 font-semibold tabular-nums">{formatNumber(row.engagement)}</span>
                      </div>
                    </td>
                    <td className="px-3 py-3 text-right tabular-nums">
                      {row.rating == null ? (
                        <span className="text-muted">—</span>
                      ) : (
                        <span className="inline-flex items-center gap-1">
                          {row.rating.toFixed(1)} <StarIcon size={12} className="fill-mango text-mango" />
                        </span>
                      )}
                    </td>
                    <td className="px-3 py-3 text-right tabular-nums">{formatNumber(row.reviews)}</td>
                    <td className="px-3 py-3 text-right tabular-nums">{formatNumber(row.favorites)}</td>
                    <td className="px-3 py-3 text-right tabular-nums">{formatNumber(row.recommendations)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {data && rows.length === 0 && <p className="px-6 py-12 text-center text-sm text-muted">No restaurants match the selected municipality and food category.</p>}
          <Pagination meta={data?.meta} onPage={(page) => setTable({ ...current, page })} />
        </>
      )}
    </Card>
  );
}

export default memo(TopRestaurantsTable);
