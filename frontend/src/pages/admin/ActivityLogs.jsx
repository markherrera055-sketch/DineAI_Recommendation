import { useState } from 'react';
import { Link } from 'react-router';
import { Cell, DataTable } from '../../components/admin/Table';
import { ErrorPanel, PageHeader } from '../../components/ui/PageStates';
import Pagination from '../../components/ui/Pagination';
import { useApiData } from '../../hooks/useApiData';
import { formatDateTime } from '../../lib/format';

/** Only these actions concern a restaurant owner, so they can link to the application. */
const APPLICATION_ACTIONS = ['owner.registered', 'application.approved', 'application.rejected'];

export default function ActivityLogs() {
  const [page, setPage] = useState(1);
  const { data, error, isLoading } = useApiData('/api/admin/activity-logs', { page });
  const entries = data?.data ?? [];

  return (
    <>
      <PageHeader title="Activity Logs" subtitle="Registrations, application reviews, account changes and restaurant updates." />

      <div className="mt-7">
        {error && !data ? (
          <ErrorPanel error={error} />
        ) : (
          <DataTable
            columns={['When', 'Who', 'Activity', '']}
            isLoading={isLoading}
            isEmpty={entries.length === 0}
            emptyMessage="No activity recorded yet."
            footer={<Pagination meta={data?.meta} onPage={setPage} />}
          >
            {entries.map((entry) => (
              <tr key={entry.id}>
                <Cell className="whitespace-nowrap text-muted">{formatDateTime(entry.created_at)}</Cell>
                <Cell>
                  {entry.actor ? (
                    <>
                      <p className="font-medium whitespace-nowrap">{entry.actor.name}</p>
                      <p className="text-[12px] text-muted">{entry.actor.role_label}</p>
                    </>
                  ) : (
                    <span className="text-muted">System</span>
                  )}
                </Cell>
                <Cell>
                  <p>{entry.description}</p>
                  {entry.properties?.reason && <p className="mt-0.5 text-[13px] text-muted">Reason: {entry.properties.reason}</p>}
                </Cell>
                <Cell className="text-right">
                  {entry.subject_user_id && APPLICATION_ACTIONS.includes(entry.action) && (
                    <Link to={`/admin/applications/${entry.subject_user_id}`} className="text-[13px] font-semibold whitespace-nowrap text-forest hover:underline">
                      View application
                    </Link>
                  )}
                </Cell>
              </tr>
            ))}
          </DataTable>
        )}
      </div>
    </>
  );
}
