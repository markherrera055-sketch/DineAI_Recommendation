import { Link } from 'react-router';
import { useApiData } from '../../hooks/useApiData';
import { formatDate, formatDateTime } from '../../lib/format';
import Button from '../ui/Button';
import Dialog from '../ui/Dialog';
import { Spinner } from '../ui/PageStates';
import StatusBadge from '../ui/StatusBadge';

function Row({ label, children }) {
  return (
    <div className="flex justify-between gap-4 py-2 text-sm">
      <dt className="text-muted">{label}</dt>
      <dd className="text-right font-medium">{children}</dd>
    </div>
  );
}

/** Read-only account details for administrators. */
export default function AccountDetailsDialog({ accountId, onClose }) {
  const { data, error } = useApiData(`/api/admin/users/${accountId}`);
  const account = data?.data;
  const details = data?.details;

  return (
    <Dialog open onClose={onClose} title={account?.name ?? 'Account details'} className="max-w-lg" footer={<Button onClick={onClose}>Close</Button>}>
      {!data && !error && <Spinner />}
      {error && <p className="text-sm text-danger">This account couldn’t be loaded.</p>}
      {account && (
        <>
          <dl className="divide-y divide-line">
            <Row label="Email">{account.email}</Row>
            <Row label="Contact number">{account.contact_number ?? '—'}</Row>
            <Row label="Role">{account.role_label}</Row>
            <Row label="Status">
              <StatusBadge status={account.status} label={account.status_label} />
            </Row>
            <Row label="Joined">{formatDate(account.created_at)}</Row>
            {details.restaurant && (
              <Row label="Restaurant">
                <Link to={`/admin/restaurants/${details.restaurant.id}`} className="text-forest hover:underline">
                  {details.restaurant.name}
                </Link>{' '}
                ({details.restaurant.status_label})
              </Row>
            )}
            {details.approved_by && <Row label="Approved by">{details.approved_by}</Row>}
            {details.rejection_reason && <Row label="Rejection reason">{details.rejection_reason}</Row>}
            <Row label="Favorites · reviews">
              {details.favorites_count} · {details.reviews_count}
            </Row>
            <Row label="Recorded interactions">{details.interactions_count}</Row>
            <Row label="Last activity">{formatDateTime(details.last_interaction_at)}</Row>
            {details.preferences && (
              <Row label="Food preferences">
                {[details.preferences.categories.map((category) => category.name).join(', '), details.preferences.budget_range_label, details.preferences.preferred_location_label ?? 'Anywhere']
                  .filter(Boolean)
                  .join(' · ')}
              </Row>
            )}
          </dl>
          {data.history.length > 0 && (
            <>
              <h3 className="mt-5 text-sm font-semibold">Recent account activity</h3>
              <ul className="mt-2 max-h-48 space-y-2 overflow-y-auto text-[13px]">
                {data.history.map((entry) => (
                  <li key={entry.id}>
                    {entry.description} <span className="text-muted">· {formatDateTime(entry.created_at)}</span>
                  </li>
                ))}
              </ul>
            </>
          )}
        </>
      )}
    </Dialog>
  );
}
