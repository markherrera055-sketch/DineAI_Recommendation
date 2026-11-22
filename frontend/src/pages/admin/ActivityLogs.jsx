import { useState } from 'react';
import { Link } from 'react-router';
import LogFilters from '../../components/admin/LogFilters';
import { Cell, DataTable } from '../../components/admin/Table';
import { ErrorPanel, PageHeader } from '../../components/ui/PageStates';
import Pagination from '../../components/ui/Pagination';
import { useApiData } from '../../hooks/useApiData';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { formatDateTime } from '../../lib/format';
import { EMPTY_LOG_FILTERS } from '../../lib/logFilters';

/** Only these actions concern a restaurant owner, so they can link to the application. */
const APPLICATION_ACTIONS = ['owner.registered', 'application.approved', 'application.rejected'];

export default function ActivityLogs() {
  const [page, setPage] = useState(1);
  const [filters, setFilters] = useState(EMPTY_LOG_FILTERS);
  const search = useDebouncedValue(filters.search.trim());
  const rangeIsValid = !(filters.from && filters.to && filters.to < filters.from);
  const params = {
    search,
    category: filters.option,
    from: rangeIsValid ? filters.from : '',
    to: rangeIsValid ? filters.to : '',
    direction: filters.direction === 'desc' ? '' : filters.direction,
  };
  const { data, error, isLoading } = useApiData('/api/admin/activity-logs', { ...params, page });
  const entries = data?.data ?? [];

  function updateFilters(patch) {
    setFilters((current) => ({ ...current, ...patch }));
    setPage(1);
  }

  return (
    <>
      <PageHeader title="Activity Logs" subtitle="Registrations, application reviews, account changes and restaurant updates." />

      <div className="mt-7 space-y-4">
        <LogFilters
          values={filters}
          onChange={updateFilters}
          options={data?.categories ?? []}
          optionLabel="Filter by category"
          allLabel="All categories"
          searchPlaceholder="Search activity or person"
          exportPath="/api/admin/activity-logs/export"
          exportName="dineai-activity-logs.csv"
        />

        {error && !data ? (
          <ErrorPanel error={error} />
        ) : (
          <DataTable
            columns={['When', 'Who', 'Activity', '']}
            isLoading={isLoading}
            isEmpty={entries.length === 0}
            emptyMessage={search || filters.option || filters.from || filters.to ? 'No activity matches these filters.' : 'No activity recorded yet.'}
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
