import { memo } from 'react';
import { Link } from 'react-router';
import { useApiData } from '../../hooks/useApiData';
import { describeApiError } from '../../lib/api';
import { formatDateTime } from '../../lib/format';
import Card from '../ui/Card';
import { ArrowRightIcon, ClipboardIcon, FlagIcon, ShieldIcon, StoreIcon } from '../ui/Icons';

/** Live to-dos from GET /api/admin/dashboard, each linking to the page that resolves it. */
const ATTENTION = [
  { key: 'pending_applications', label: 'Pending owner applications', icon: ClipboardIcon, to: '/admin/applications?status=pending' },
  { key: 'open_reports', label: 'Open review reports', icon: FlagIcon, to: '/admin/reviews?reported=1' },
  { key: 'suspended_restaurants', label: 'Suspended restaurants', icon: StoreIcon, to: '/admin/restaurants?status=suspended' },
  // Spans customers and owners, and the accounts pages have no status link, so it's a count only.
  { key: 'suspended_accounts', label: 'Suspended accounts', icon: ShieldIcon },
];

function Panel({ title, link, linkLabel, children }) {
  return (
    <Card as="section" className="p-5 shadow-sm shadow-ink/[0.03] sm:p-6">
      <div className="flex items-center justify-between gap-3">
        <h2 className="text-[17px] leading-tight font-bold tracking-tight">{title}</h2>
        <Link to={link} className="inline-flex items-center gap-1 text-[13px] font-semibold text-forest hover:underline">
          {linkLabel} <ArrowRightIcon size={13} />
        </Link>
      </div>
      {children}
    </Card>
  );
}

/** "Needs attention" counts and the latest administrator activity, under the analytics. */
function DashboardActivity() {
  const { data, error } = useApiData('/api/admin/dashboard');

  if (error && !data) {
    return <p className="rounded-2xl border border-danger/30 bg-danger-soft/40 p-4 text-sm text-danger">Couldn’t load admin activity. {describeApiError(error).message}</p>;
  }

  return (
    <div className="grid gap-6 xl:grid-cols-2">
      <Panel title="Needs attention" link="/admin/applications" linkLabel="Applications">
        <ul className="mt-4 divide-y divide-line">
          {ATTENTION.map((item) => {
            const count = data?.metrics[item.key];
            const Row = item.to ? Link : 'div';
            return (
              <li key={item.key}>
                <Row {...(item.to ? { to: item.to } : {})} className={`-mx-2 flex items-center gap-3 rounded-lg px-2 py-3 ${item.to ? 'hover:bg-canvas' : ''}`}>
                  <span className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-mint text-forest">
                    <item.icon size={15} />
                  </span>
                  <span className="flex-1 text-sm">{item.label}</span>
                  {count == null ? (
                    <span className="h-5 w-8 animate-pulse rounded bg-canvas" />
                  ) : (
                    <span className={count > 0 ? 'rounded-full bg-tangerine/15 px-2.5 py-0.5 text-[13px] font-bold text-[#a14b14]' : 'text-[13px] font-semibold text-muted'}>{count}</span>
                  )}
                </Row>
              </li>
            );
          })}
        </ul>
      </Panel>

      <Panel title="Recent activity" link="/admin/activity-logs" linkLabel="Activity logs">
        {!data ? (
          <div className="mt-4 space-y-3">
            {[1, 2, 3, 4].map((row) => (
              <span key={row} className="block h-9 animate-pulse rounded bg-canvas" />
            ))}
          </div>
        ) : data.recent_activity.length === 0 ? (
          <p className="mt-6 text-sm text-muted">No activity recorded yet.</p>
        ) : (
          <ul className="mt-4 divide-y divide-line">
            {data.recent_activity.slice(0, 5).map((entry) => (
              <li key={entry.id} className="py-3">
                <p className="text-sm">{entry.description}</p>
                <p className="mt-0.5 text-[12px] text-muted">{formatDateTime(entry.created_at)}</p>
              </li>
            ))}
          </ul>
        )}
      </Panel>
    </div>
  );
}

export default memo(DashboardActivity);
