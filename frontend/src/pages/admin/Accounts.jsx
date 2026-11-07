import { useState } from 'react';
import { Link } from 'react-router';
import AccountAccessActions from '../../components/admin/AccountAccessActions';
import AccountDetailsDialog from '../../components/admin/AccountDetailsDialog';
import CreateOwnerDialog from '../../components/admin/CreateOwnerDialog';
import { ActionsCell, Cell, DataTable, ListToolbar } from '../../components/admin/Table';
import Button from '../../components/ui/Button';
import { PlusIcon } from '../../components/ui/Icons';
import { ErrorPanel, PageHeader } from '../../components/ui/PageStates';
import Pagination from '../../components/ui/Pagination';
import StatusBadge from '../../components/ui/StatusBadge';
import { useApiData } from '../../hooks/useApiData';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { formatDate } from '../../lib/format';
import { ROLES, STATUSES } from '../../lib/roles';

const PAGES = {
  [ROLES.customer]: {
    title: 'Customers',
    subtitle: 'Customer accounts can use DineAI immediately. Suspend an account to block access without deleting it.',
    columns: ['Name', 'Email', 'Preferences', 'Joined', 'Status', 'Actions'],
    tabs: [
      { value: '', label: 'All' },
      { value: STATUSES.approved, label: 'Active' },
      { value: STATUSES.suspended, label: 'Suspended' },
    ],
  },
  [ROLES.restaurantOwner]: {
    title: 'Restaurant Owners',
    subtitle: 'Only administrators create owner accounts, each linked to one existing restaurant. Suspending an owner also hides their restaurant from customers.',
    columns: ['Name', 'Email', 'Restaurant', 'Contact Number', 'Joined', 'Status', 'Actions'],
    tabs: [
      { value: '', label: 'All' },
      { value: STATUSES.pending, label: 'Pending' },
      { value: STATUSES.approved, label: 'Approved' },
      { value: STATUSES.rejected, label: 'Rejected' },
      { value: STATUSES.suspended, label: 'Suspended' },
    ],
  },
};

/** Customer or restaurant owner accounts, depending on `role`. */
export default function Accounts({ role }) {
  const config = PAGES[role];
  const [status, setStatus] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [viewing, setViewing] = useState(null);
  const [isCreating, setIsCreating] = useState(false);
  const debouncedSearch = useDebouncedValue(search.trim());

  const { data, error, isLoading, reload } = useApiData('/api/admin/users', { role, status, search: debouncedSearch, page });
  const accounts = data?.data ?? [];
  const isOwners = role === ROLES.restaurantOwner;

  return (
    <>
      <PageHeader title={config.title} subtitle={config.subtitle}>
        {isOwners && (
          <Button onClick={() => setIsCreating(true)}>
            <PlusIcon size={14} /> Add owner account
          </Button>
        )}
      </PageHeader>

      <div className="mt-7 space-y-4">
        <ListToolbar
          tabs={config.tabs}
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
          searchPlaceholder="Search name or email"
        />

        {error && !data ? (
          <ErrorPanel error={error} />
        ) : (
          <DataTable
            columns={config.columns}
            isLoading={isLoading}
            isEmpty={accounts.length === 0}
            emptyMessage="No accounts match these filters."
            footer={<Pagination meta={data?.meta} onPage={setPage} />}
          >
            {accounts.map((account) => (
              <tr key={account.id} className="hover:bg-canvas/50">
                <Cell className="font-semibold whitespace-nowrap">{account.name}</Cell>
                <Cell className="whitespace-nowrap text-muted">{account.email}</Cell>
                {isOwners ? (
                  <>
                    <Cell>
                      {account.restaurant_id ? (
                        <Link to={`/admin/restaurants/${account.restaurant_id}`} className="font-semibold text-forest hover:underline">
                          {account.restaurant_name}
                        </Link>
                      ) : (
                        <span className="text-muted">Not assigned</span>
                      )}
                    </Cell>
                    <Cell className="whitespace-nowrap">{account.contact_number ?? '—'}</Cell>
                  </>
                ) : (
                  <Cell>{account.preferences_completed ? 'Completed' : <span className="text-muted">Not yet</span>}</Cell>
                )}
                <Cell className="whitespace-nowrap">{formatDate(account.created_at)}</Cell>
                <Cell>
                  <StatusBadge status={account.status} label={account.status_label} />
                </Cell>
                <ActionsCell>
                  <button type="button" onClick={() => setViewing(account.id)} className="text-[13px] font-semibold whitespace-nowrap text-forest hover:underline">
                    View details
                  </button>
                  {/* Applications only exist for owners who used the retired public registration. */}
                  {isOwners && [STATUSES.pending, STATUSES.rejected].includes(account.status) && (
                    <Link to={`/admin/applications/${account.id}`} className="text-[13px] font-semibold whitespace-nowrap text-forest hover:underline">
                      View application
                    </Link>
                  )}
                  <AccountAccessActions account={account} onChanged={reload} />
                </ActionsCell>
              </tr>
            ))}
          </DataTable>
        )}
      </div>
      {viewing && <AccountDetailsDialog accountId={viewing} onClose={() => setViewing(null)} />}
      {isCreating && (
        <CreateOwnerDialog
          onClose={() => setIsCreating(false)}
          onCreated={() => {
            setIsCreating(false);
            setStatus('');
            setSearch('');
            setPage(1);
            reload();
          }}
        />
      )}
    </>
  );
}
