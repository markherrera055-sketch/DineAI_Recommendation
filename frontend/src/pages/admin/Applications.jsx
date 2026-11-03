import { useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import ApplicationActions from '../../components/admin/ApplicationActions';
import { ActionsCell, Cell, DataTable, ListToolbar } from '../../components/admin/Table';
import { ErrorPanel, PageHeader } from '../../components/ui/PageStates';
import Pagination from '../../components/ui/Pagination';
import StatusBadge from '../../components/ui/StatusBadge';
import { useApiData } from '../../hooks/useApiData';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { formatDate } from '../../lib/format';
import { STATUSES } from '../../lib/roles';

const STATUS_TABS = [
  { value: '', label: 'All' },
  { value: STATUSES.pending, label: 'Pending' },
  { value: STATUSES.approved, label: 'Approved' },
  { value: STATUSES.rejected, label: 'Rejected' },
  { value: STATUSES.suspended, label: 'Suspended' },
];

const COLUMNS = ['Owner Name', 'Restaurant Name', 'Email', 'Contact Number', 'Municipality', 'Date Submitted', 'Status', 'Actions'];

export default function Applications() {
  // The status filter lives in the URL so dashboard links like ?status=pending work.
  const [searchParams, setSearchParams] = useSearchParams();
  const status = STATUS_TABS.some((tab) => tab.value === searchParams.get('status')) ? searchParams.get('status') : '';
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const debouncedSearch = useDebouncedValue(search.trim());

  const { data, error, isLoading, reload } = useApiData('/api/admin/applications', { status, search: debouncedSearch, page });
  const applications = data?.data ?? [];
  const counts = data?.counts ?? {};
  const total = Object.values(counts).reduce((sum, count) => sum + count, 0);

  const tabs = STATUS_TABS.map((tab) => ({ ...tab, count: tab.value ? (counts[tab.value] ?? 0) : total }));

  return (
    <>
      <PageHeader title="Restaurant Applications" subtitle="Review restaurant owner registrations before their restaurants appear on DineAI." />

      <div className="mt-7 space-y-4">
        <ListToolbar
          tabs={tabs}
          activeTab={status}
          onTab={(value) => {
            setSearchParams(value ? { status: value } : {}, { replace: true });
            setPage(1);
          }}
          search={search}
          onSearch={(value) => {
            setSearch(value);
            setPage(1);
          }}
          searchPlaceholder="Search owner, email or restaurant"
        />

        {error && !data ? (
          <ErrorPanel error={error} />
        ) : (
          <DataTable
            columns={COLUMNS}
            isLoading={isLoading}
            isEmpty={applications.length === 0}
            emptyMessage={search ? 'No applications match your search.' : 'No applications with this status.'}
            footer={<Pagination meta={data?.meta} onPage={setPage} />}
          >
            {applications.map((application) => (
              <tr key={application.id} className="hover:bg-canvas/50">
                <Cell className="font-semibold whitespace-nowrap">{application.owner_name}</Cell>
                <Cell>{application.restaurant?.name ?? <span className="text-muted">Not provided</span>}</Cell>
                <Cell className="whitespace-nowrap text-muted">{application.email}</Cell>
                <Cell className="whitespace-nowrap">{application.contact_number ?? '—'}</Cell>
                <Cell>{application.restaurant?.municipality_label ?? '—'}</Cell>
                <Cell className="whitespace-nowrap">{formatDate(application.submitted_at)}</Cell>
                <Cell>
                  <StatusBadge status={application.status} label={application.status_label} />
                </Cell>
                <ActionsCell>
                  <Link to={`/admin/applications/${application.id}`} className="text-[13px] font-semibold whitespace-nowrap text-forest hover:underline">
                    View details
                  </Link>
                  <ApplicationActions application={application} onChanged={reload} />
                </ActionsCell>
              </tr>
            ))}
          </DataTable>
        )}
      </div>
    </>
  );
}
