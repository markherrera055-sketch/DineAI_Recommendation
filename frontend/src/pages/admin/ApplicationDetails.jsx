import { Link, useParams } from 'react-router';
import AccountAccessActions from '../../components/admin/AccountAccessActions';
import ApplicationActions from '../../components/admin/ApplicationActions';
import Card, { CardTitle } from '../../components/ui/Card';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import StatusBadge from '../../components/ui/StatusBadge';
import { useApiData } from '../../hooks/useApiData';
import { formatDateTime } from '../../lib/format';

function Detail({ label, children }) {
  return (
    <div className="py-3 sm:grid sm:grid-cols-[170px_1fr] sm:gap-4">
      <dt className="text-[13px] font-semibold text-muted">{label}</dt>
      <dd className="mt-1 text-[15px] break-words whitespace-pre-line text-ink sm:mt-0">{children || '—'}</dd>
    </div>
  );
}

export default function ApplicationDetails() {
  const { id } = useParams();
  const { data, error, isLoading, reload } = useApiData(`/api/admin/applications/${encodeURIComponent(id)}`);
  const application = data?.data;
  const restaurant = application?.restaurant;

  return (
    <>
      <Link to="/admin/applications" className="text-[13px] font-semibold text-forest hover:underline">
        ← Back to applications
      </Link>
      <div className="mt-3">
        <PageHeader title={restaurant?.name ?? 'Application details'} subtitle={application ? `Submitted by ${application.owner_name}` : undefined}>
          {application && (
            <div className="flex flex-wrap items-center gap-3">
              <StatusBadge status={application.status} label={application.status_label} className="h-8 px-3 text-[13px]" />
              <ApplicationActions application={application} onChanged={reload} size="md" />
              <AccountAccessActions account={{ ...application, name: application.owner_name }} onChanged={reload} />
            </div>
          )}
        </PageHeader>
      </div>

      {isLoading && !application && <LoadingPanel />}
      {error && !application && (
        <div className="mt-7">
          <ErrorPanel
            error={error}
            notFoundTitle="Application not found"
            notFoundMessage="There is no restaurant owner application with this ID."
            backTo="/admin/applications"
            backLabel="Back to applications"
          />
        </div>
      )}

      {application && (
        <div className="mt-7 grid gap-6 xl:grid-cols-[minmax(0,1fr)_380px]">
          <div className="space-y-6">
            <Card as="section" className="p-5 sm:p-6">
              <CardTitle>Restaurant</CardTitle>
              {restaurant ? (
                <dl className="mt-2 divide-y divide-line">
                  <Detail label="Name">{restaurant.name}</Detail>
                  <Detail label="Description">{restaurant.description}</Detail>
                  <Detail label="Address">{restaurant.address}</Detail>
                  <Detail label="Municipality">{restaurant.municipality_label}</Detail>
                  <Detail label="Contact number">{restaurant.contact_number}</Detail>
                </dl>
              ) : (
                <p className="mt-3 text-sm text-muted">This owner registered before restaurant applications existed and hasn’t submitted restaurant details.</p>
              )}
            </Card>

            <Card as="section" className="p-5 sm:p-6">
              <CardTitle>Owner</CardTitle>
              <dl className="mt-2 divide-y divide-line">
                <Detail label="Full name">{application.owner_name}</Detail>
                <Detail label="Email">{application.email}</Detail>
                <Detail label="Contact number">{application.contact_number}</Detail>
              </dl>
            </Card>
          </div>

          <div className="space-y-6">
            <Card as="section" className="p-5 sm:p-6">
              <CardTitle>Review</CardTitle>
              <dl className="mt-2 divide-y divide-line">
                <Detail label="Status">
                  <StatusBadge status={application.status} label={application.status_label} />
                </Detail>
                <Detail label="Submitted">{formatDateTime(application.submitted_at)}</Detail>
                {application.approved_at && <Detail label="Approved">{formatDateTime(application.approved_at)}</Detail>}
                {application.approved_by && <Detail label="Approved by">{application.approved_by.name}</Detail>}
                {application.rejection_reason && <Detail label="Rejection reason">{application.rejection_reason}</Detail>}
              </dl>
            </Card>

            <Card as="section" className="p-5 sm:p-6">
              <CardTitle>History</CardTitle>
              {data.history.length === 0 ? (
                <p className="mt-3 text-sm text-muted">No recorded activity yet.</p>
              ) : (
                <ol className="mt-4 space-y-4 border-l-2 border-mint pl-4">
                  {data.history.map((entry) => (
                    <li key={entry.id}>
                      <p className="text-sm">{entry.description}</p>
                      {entry.properties?.reason && <p className="mt-1 text-[13px] text-muted">Reason: {entry.properties.reason}</p>}
                      <p className="mt-0.5 text-[12px] text-muted">{formatDateTime(entry.created_at)}</p>
                    </li>
                  ))}
                </ol>
              )}
            </Card>
          </div>
        </div>
      )}
    </>
  );
}
