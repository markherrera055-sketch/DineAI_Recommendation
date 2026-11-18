import { useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import { ActionsCell, Cell, DataTable, ListToolbar } from '../../components/admin/Table';
import Badge from '../../components/ui/Badge';
import Button from '../../components/ui/Button';
import { PlusIcon } from '../../components/ui/Icons';
import { ErrorPanel, PageHeader } from '../../components/ui/PageStates';
import Pagination from '../../components/ui/Pagination';
import StatusBadge from '../../components/ui/StatusBadge';
import { useApiData } from '../../hooks/useApiData';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { formatDate } from '../../lib/format';
import { SECOND_DISTRICT_MUNICIPALITIES } from '../../lib/municipalities';

const COLUMNS = ['Restaurant', 'Owner', 'Municipality', 'Menu', 'Reviews', 'Status', 'Visibility', 'Added', 'Actions'];
const STATUS_TONES = { active: 'approved', suspended: 'suspended', archived: 'rejected' };

export default function AdminRestaurants() {
  const [params] = useSearchParams();
  const [status, setStatus] = useState(params.get('status') ?? '');
  const [municipality, setMunicipality] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const debouncedSearch = useDebouncedValue(search.trim());

  const { data, error, isLoading } = useApiData('/api/admin/restaurants', { status, municipality, search: debouncedSearch, page });
  const restaurants = data?.data ?? [];
  const counts = data?.counts;
  const tabs = [
    { value: '', label: 'All', count: counts?.all },
    { value: 'active', label: 'Active', count: counts?.active },
    { value: 'hidden', label: 'Hidden from customers' },
    { value: 'suspended', label: 'Suspended', count: counts?.suspended },
    { value: 'archived', label: 'Archived', count: counts?.archived },
  ];

  return (
    <>
      <PageHeader title="Restaurants" subtitle="Every restaurant record. Customers only see active restaurants that are managed by DineAI or have an approved owner.">
        <Button as={Link} to="/admin/restaurants/new">
          <PlusIcon size={14} /> Add restaurant
        </Button>
      </PageHeader>

      <div className="mt-7 space-y-4">
        <ListToolbar
          tabs={tabs}
          activeTab={status}
          onTab={(value) => {
            setStatus(value);
            setPage(1);
          }}
          search={search}
          onSearch={(value) => {
            setSearch(value);
            setPage(1);
          }}
          searchPlaceholder="Search restaurant or owner"
        />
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
                <Cell>{restaurant.menu_items_count}</Cell>
                <Cell>{restaurant.reviews_count}</Cell>
                <Cell>
                  <StatusBadge status={STATUS_TONES[restaurant.is_archived ? 'archived' : restaurant.status]} label={restaurant.status_label} />
                </Cell>
                <Cell>
                  <Badge tone={restaurant.is_listed ? 'mint' : 'outline'} className="h-6">
                    {restaurant.is_listed ? 'Listed' : 'Hidden'}
                  </Badge>
                </Cell>
                <Cell className="whitespace-nowrap">{formatDate(restaurant.created_at)}</Cell>
                <ActionsCell>
                  <Link to={`/admin/restaurants/${restaurant.id}`} className="text-[13px] font-semibold whitespace-nowrap text-forest hover:underline">
                    Manage
                  </Link>
                </ActionsCell>
              </tr>
            ))}
          </DataTable>
        )}
      </div>
    </>
  );
}
