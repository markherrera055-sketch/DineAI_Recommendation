import { useState } from 'react';
import { Link } from 'react-router';
import { Cell, DataTable } from '../../components/admin/Table';
import Badge from '../../components/ui/Badge';
import { ErrorPanel, PageHeader } from '../../components/ui/PageStates';
import Pagination from '../../components/ui/Pagination';
import StatusBadge from '../../components/ui/StatusBadge';
import { useApiData } from '../../hooks/useApiData';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { formatDate } from '../../lib/format';
import { SECOND_DISTRICT_MUNICIPALITIES } from '../../lib/municipalities';

const COLUMNS = ['Restaurant', 'Owner', 'Municipality', 'Contact Number', 'Menu Items', 'Map Pin', 'Visibility', 'Added'];

export default function AdminRestaurants() {
  const [municipality, setMunicipality] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const debouncedSearch = useDebouncedValue(search.trim());

  const { data, error, isLoading } = useApiData('/api/admin/restaurants', { municipality, search: debouncedSearch, page });
  const restaurants = data?.data ?? [];

  return (
    <>
      <PageHeader
        title="Restaurants"
        subtitle="Every restaurant record. Only restaurants with an approved owner (or managed by DineAI) are visible to customers."
      />

      <div className="mt-7 space-y-4">
        <div className="flex flex-col gap-3 sm:flex-row sm:justify-between">
          <select
            value={municipality}
            onChange={(event) => {
              setMunicipality(event.target.value);
              setPage(1);
            }}
            aria-label="Filter by municipality"
            className="h-10 rounded-lg border border-line bg-white px-3 text-sm focus:border-forest focus:outline-none sm:w-60"
          >
            <option value="">All municipalities</option>
            {SECOND_DISTRICT_MUNICIPALITIES.map((option) => (
              <option key={option.value} value={option.value}>
                {option.label}
              </option>
            ))}
          </select>
          <input
            type="search"
            value={search}
            onChange={(event) => {
              setSearch(event.target.value);
              setPage(1);
            }}
            placeholder="Search restaurant name"
            aria-label="Search restaurant name"
            className="h-10 w-full rounded-lg border border-line bg-white px-3.5 text-sm focus:border-forest focus:outline-none sm:w-72"
          />
        </div>

        {error && !data ? (
          <ErrorPanel error={error} />
        ) : (
          <DataTable
            columns={COLUMNS}
            isLoading={isLoading}
            isEmpty={restaurants.length === 0}
            emptyMessage="No restaurants match these filters."
            footer={<Pagination meta={data?.meta} onPage={setPage} />}
          >
            {restaurants.map((restaurant) => (
              <tr key={restaurant.id} className="hover:bg-canvas/50">
                <Cell>
                  <p className="font-semibold">{restaurant.name}</p>
                  {restaurant.address && <p className="text-[13px] text-muted">{restaurant.address}</p>}
                </Cell>
                <Cell>
                  {restaurant.owner ? (
                    <span className="flex flex-col items-start gap-1">
                      <Link to={`/admin/applications/${restaurant.owner.id}`} className="font-medium text-forest hover:underline">
                        {restaurant.owner.name}
                      </Link>
                      <StatusBadge status={restaurant.owner.status} label={restaurant.owner.status_label} />
                    </span>
                  ) : (
                    <span className="text-muted">Managed by DineAI</span>
                  )}
                </Cell>
                <Cell>{restaurant.municipality_label}</Cell>
                <Cell className="whitespace-nowrap">{restaurant.contact_number ?? '—'}</Cell>
                <Cell>{restaurant.menu_items_count}</Cell>
                <Cell>{restaurant.has_location ? 'Set' : <span className="text-muted">Not set</span>}</Cell>
                <Cell>
                  <Badge tone={restaurant.is_listed ? 'mint' : 'outline'} className="h-6">
                    {restaurant.is_listed ? 'Listed' : 'Hidden'}
                  </Badge>
                </Cell>
                <Cell className="whitespace-nowrap">{formatDate(restaurant.created_at)}</Cell>
              </tr>
            ))}
          </DataTable>
        )}
      </div>
    </>
  );
}
