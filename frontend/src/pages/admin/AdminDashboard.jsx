import { Link } from 'react-router';
import Card, { CardTitle } from '../../components/ui/Card';
import { ArrowRightIcon } from '../../components/ui/Icons';
import { MetricCard } from '../../components/ui/Metric';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import { useApiData } from '../../hooks/useApiData';
import { formatDate, formatDateTime } from '../../lib/format';

const METRICS = [
  { key: 'total_customers', label: 'Total Customers', note: 'Registered customer accounts', to: '/admin/customers' },
  { key: 'total_restaurant_owners', label: 'Total Restaurant Owners', note: 'All owner accounts', to: '/admin/owners' },
  { key: 'total_restaurants', label: 'Total Restaurants', note: 'Not counting archived ones', to: '/admin/restaurants' },
  { key: 'approved_restaurants', label: 'Listed Restaurants', note: 'Visible to customers right now', to: '/admin/restaurants?status=active' },
  { key: 'pending_applications', label: 'Pending Applications', note: 'Waiting for your review', to: '/admin/applications?status=pending' },
  { key: 'rejected_applications', label: 'Rejected Applications', note: 'Not approved', to: '/admin/applications?status=rejected' },
  { key: 'suspended_restaurants', label: 'Suspended Restaurants', note: 'Hidden by an administrator', to: '/admin/restaurants?status=suspended' },
  { key: 'suspended_accounts', label: 'Suspended Accounts', note: 'Access temporarily blocked' },
  { key: 'total_menu_items', label: 'Menu Items', note: 'Dishes across all restaurants', to: '/admin/menu-items' },
  { key: 'total_reviews', label: 'Customer Reviews', note: 'Including hidden ones', to: '/admin/reviews' },
  { key: 'open_reports', label: 'Open Review Reports', note: 'Flagged by customers', to: '/admin/reviews?reported=1' },
  { key: 'total_favorites', label: 'Favorites Saved', note: 'Restaurants saved by customers' },
  { key: 'recommendations_shown_30d', label: 'Recommendations Shown', note: 'Last 30 days', to: '/admin/analytics' },
  { key: 'recommendation_clicks_30d', label: 'Recommendation Clicks', note: 'Last 30 days', to: '/admin/analytics' },
  { key: 'customers_with_preferences', label: 'Personalized Customers', note: 'Finished food preference onboarding' },
];

export default function AdminDashboard() {
  const { data, error, isLoading } = useApiData('/api/admin/dashboard');

  return (
    <>
      <PageHeader title="System Admin Dashboard" subtitle="Live totals from the DineAI database." />

      {isLoading && !data && <LoadingPanel />}
      {error && (
        <div className="mt-7">
          <ErrorPanel error={error} />
        </div>
      )}

      {data && (
        <>
          <section aria-label="Totals" className="mt-7 grid gap-4 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-5">
            {METRICS.map((metric) =>
              metric.to ? (
                <Link key={metric.key} to={metric.to} className="rounded-2xl transition-shadow hover:shadow-md hover:shadow-ink/5">
                  <MetricCard label={metric.label} value={data.metrics[metric.key]} note={metric.note} />
                </Link>
              ) : (
                <MetricCard key={metric.key} label={metric.label} value={data.metrics[metric.key]} note={metric.note} />
              ),
            )}
          </section>

          <div className="mt-8 grid gap-6 xl:grid-cols-2">
            <Card as="section" className="p-5 sm:p-6">
              <div className="flex items-center justify-between gap-3">
                <CardTitle>Waiting for review</CardTitle>
                <Link to="/admin/applications?status=pending" className="inline-flex items-center gap-1 text-[13px] font-semibold text-forest hover:underline">
                  All applications <ArrowRightIcon size={13} />
                </Link>
              </div>
              {data.pending_applications.length === 0 ? (
                <p className="mt-6 text-sm text-muted">No applications are waiting. You’re all caught up.</p>
              ) : (
                <ul className="mt-4 divide-y divide-line">
                  {data.pending_applications.map((application) => (
                    <li key={application.id} className="flex items-center justify-between gap-4 py-3">
                      <div className="min-w-0">
                        <p className="truncate font-semibold">{application.restaurant?.name ?? 'No restaurant details'}</p>
                        <p className="truncate text-[13px] text-muted">
                          {application.owner_name} · {application.restaurant?.municipality_label ?? '—'} · {formatDate(application.submitted_at)}
                        </p>
                      </div>
                      <Link to={`/admin/applications/${application.id}`} className="shrink-0 text-[13px] font-semibold text-forest hover:underline">
                        Review
                      </Link>
                    </li>
                  ))}
                </ul>
              )}
            </Card>

            <Card as="section" className="p-5 sm:p-6">
              <div className="flex items-center justify-between gap-3">
                <CardTitle>Recent activity</CardTitle>
                <Link to="/admin/activity-logs" className="inline-flex items-center gap-1 text-[13px] font-semibold text-forest hover:underline">
                  Activity logs <ArrowRightIcon size={13} />
                </Link>
              </div>
              {data.recent_activity.length === 0 ? (
                <p className="mt-6 text-sm text-muted">No activity recorded yet.</p>
              ) : (
                <ul className="mt-4 divide-y divide-line">
                  {data.recent_activity.map((entry) => (
                    <li key={entry.id} className="py-3">
                      <p className="text-sm">{entry.description}</p>
                      <p className="mt-0.5 text-[12px] text-muted">{formatDateTime(entry.created_at)}</p>
                    </li>
                  ))}
                </ul>
              )}
            </Card>
          </div>
        </>
      )}
    </>
  );
}
