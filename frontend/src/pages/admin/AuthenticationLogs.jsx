import { useState } from 'react';
import LogFilters from '../../components/admin/LogFilters';
import { Cell, DataTable } from '../../components/admin/Table';
import Card from '../../components/ui/Card';
import { ErrorPanel, PageHeader } from '../../components/ui/PageStates';
import Pagination from '../../components/ui/Pagination';
import { useApiData } from '../../hooks/useApiData';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { cn } from '../../lib/cn';
import { formatDateTime } from '../../lib/format';
import { EMPTY_LOG_FILTERS } from '../../lib/logFilters';

const CHANNEL_LABELS = { session: 'Website', token: 'API token', google: 'Google' };

const SUMMARY = [
  { key: 'login_succeeded', label: 'Sign-ins today' },
  { key: 'login_failed', label: 'Wrong passwords today', warning: true },
  { key: 'locked_out', label: 'Lockouts today', warning: true },
  { key: 'login_refused', label: 'Refused today', warning: true },
];

/** A short browser description from a user-agent string. */
function describeBrowser(userAgent) {
  if (!userAgent) return 'Unknown browser';
  const browser = /Edg\//.test(userAgent)
    ? 'Edge'
    : /OPR\//.test(userAgent)
      ? 'Opera'
      : /Chrome\//.test(userAgent)
        ? 'Chrome'
        : /Firefox\//.test(userAgent)
          ? 'Firefox'
          : /Safari\//.test(userAgent)
            ? 'Safari'
            : null;
  const device = /Android/.test(userAgent) ? 'Android' : /iPhone|iPad/.test(userAgent) ? 'iOS' : /Windows/.test(userAgent) ? 'Windows' : /Mac OS/.test(userAgent) ? 'macOS' : /Linux/.test(userAgent) ? 'Linux' : null;
  return [browser, device].filter(Boolean).join(' on ') || userAgent.slice(0, 40);
}

/** Security log: sign-ins, wrong passwords, lockouts, sign-outs and API tokens. */
export default function AuthenticationLogs() {
  const [page, setPage] = useState(1);
  const [filters, setFilters] = useState(EMPTY_LOG_FILTERS);
  const search = useDebouncedValue(filters.search.trim());
  const rangeIsValid = !(filters.from && filters.to && filters.to < filters.from);
  const params = {
    search,
    event: filters.option,
    from: rangeIsValid ? filters.from : '',
    to: rangeIsValid ? filters.to : '',
    direction: filters.direction === 'desc' ? '' : filters.direction,
  };
  const { data, error, isLoading } = useApiData('/api/admin/authentication-logs', { ...params, page });
  const entries = data?.data ?? [];

  function updateFilters(patch) {
    setFilters((current) => ({ ...current, ...patch }));
    setPage(1);
  }

  return (
    <>
      <PageHeader title="Authentication Logs" subtitle="Every sign-in, failed attempt, lockout and sign-out, with the IP address and browser used." />

      <div className="mt-7 grid grid-cols-2 gap-3 lg:grid-cols-4">
        {SUMMARY.map((item) => {
          const count = data?.summary?.today?.[item.key];
          return (
            <Card key={item.key} className="px-4 py-3.5">
              <p className="text-[13px] text-muted">{item.label}</p>
              <p className={cn('mt-1 text-2xl font-bold', item.warning && count > 0 && 'text-danger')}>{count ?? '–'}</p>
            </Card>
          );
        })}
      </div>

      <div className="mt-4 space-y-4">
        <LogFilters
          values={filters}
          onChange={updateFilters}
          options={data?.events ?? []}
          optionLabel="Filter by event"
          allLabel="All events"
          searchPlaceholder="Search email or name"
          exportPath="/api/admin/authentication-logs/export"
          exportName="dineai-authentication-logs.csv"
        />

        {error && !data ? (
          <ErrorPanel error={error} />
        ) : (
          <DataTable
            columns={['When', 'Event', 'Account', 'Signed in with', 'IP address', 'Browser']}
            isLoading={isLoading}
            isEmpty={entries.length === 0}
            emptyMessage={search || filters.option || filters.from || filters.to ? 'No sign-in activity matches these filters.' : 'No sign-in activity recorded yet.'}
            footer={<Pagination meta={data?.meta} onPage={setPage} />}
          >
            {entries.map((entry) => (
              <tr key={entry.id}>
                <Cell className="whitespace-nowrap text-muted">{formatDateTime(entry.created_at)}</Cell>
                <Cell>
                  <span
                    className={cn(
                      'inline-flex rounded-full px-2.5 py-0.5 text-[12px] font-semibold whitespace-nowrap',
                      entry.is_warning ? 'bg-danger-soft text-danger' : 'bg-mint text-forest',
                    )}
                  >
                    {entry.event_label}
                  </span>
                </Cell>
                <Cell>
                  {entry.user ? (
                    <>
                      <p className="font-medium whitespace-nowrap">{entry.user.name}</p>
                      <p className="text-[12px] text-muted">
                        {entry.email} · {entry.user.role_label}
                      </p>
                    </>
                  ) : (
                    <>
                      <p className="text-muted">No account</p>
                      <p className="text-[12px] text-muted">{entry.email ?? '—'}</p>
                    </>
                  )}
                </Cell>
                <Cell className="whitespace-nowrap">{CHANNEL_LABELS[entry.channel] ?? entry.channel}</Cell>
                <Cell className="font-mono text-[13px] whitespace-nowrap">{entry.ip_address ?? '—'}</Cell>
                <Cell className="text-[13px] text-muted" title={entry.user_agent ?? undefined}>
                  {describeBrowser(entry.user_agent)}
                </Cell>
              </tr>
            ))}
          </DataTable>
        )}
      </div>
    </>
  );
}
