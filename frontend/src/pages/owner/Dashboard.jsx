import { Link } from 'react-router';
import Badge, { SampleTag } from '../../components/ui/Badge';
import Card, { CardTitle } from '../../components/ui/Card';
import { ArrowRightIcon } from '../../components/ui/Icons';
import { MetricCard, ProgressBar } from '../../components/ui/Metric';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import { useNotice } from '../../context/NoticeContext';
import { useSampleData } from '../../hooks/useSampleData';
import { cn } from '../../lib/cn';

function EngagementChart({ days }) {
  const max = Math.max(...days.map((day) => day.value));
  const summary = days.map((day) => `${day.label} ${day.value}`).join(', ');

  return (
    <figure className="mt-6 max-w-[600px]">
      <div role="img" aria-label={`Sample engagement for the last 7 days: ${summary}.`} className="grid h-[220px] grid-cols-7 items-end border-b border-line px-2 sm:px-4">
        {days.map((day, index) => (
          <div key={day.label} className="flex h-full items-end justify-center">
            <div
              title={`${day.label}: ${day.value} (sample)`}
              className={cn('w-[26px] rounded-[4px] sm:w-[34px]', index === days.length - 1 ? 'bg-forest' : 'bg-sage')}
              style={{ height: `${(day.value / max) * 100}%` }}
            />
          </div>
        ))}
      </div>
      <div className="grid grid-cols-7 px-2 pt-3 sm:px-4" aria-hidden="true">
        {days.map((day) => (
          <span key={day.label} className="text-center text-xs text-muted">
            {day.day}
          </span>
        ))}
      </div>
    </figure>
  );
}

function MenuPerformance({ items }) {
  const scale = Math.max(...items.map((item) => item.clicks)) * 1.25;

  return (
    <ul className="mt-6 space-y-[18px]">
      {items.map((item) => (
        <li key={item.name}>
          <p className="text-sm font-semibold">{item.name}</p>
          <div className="mt-1 flex items-center gap-3">
            <ProgressBar percent={(item.clicks / scale) * 100} label={`${item.name}: ${item.clicks} clicks`} className="h-2 flex-1" />
            <span className="w-[62px] shrink-0 -translate-y-1 text-xs text-muted">{item.clicks} clicks</span>
          </div>
        </li>
      ))}
    </ul>
  );
}

export default function Dashboard() {
  const { notifyPreview } = useNotice();
  const { data, error, isLoading } = useSampleData('/api/owner/dashboard');

  const quickActions = [
    { title: 'Menu management', description: 'Update prices and availability', onClick: () => notifyPreview('Menu management') },
    { title: 'Customer feedback', description: 'Review ratings and comments', onClick: () => notifyPreview('Customer feedback') },
    { title: 'Performance & ROI', description: 'Measure engagement and business results', to: '/owner/insights' },
  ];

  return (
    <>
      <PageHeader title="Overview" subtitle={data ? `Welcome back, ${data.restaurant_name}.` : 'Welcome back.'}>
        <div className="flex flex-wrap items-center gap-2 xl:mt-1 xl:mr-9">
          <SampleTag />
          <Badge className="min-w-[150px]">Profile verified</Badge>
        </div>
      </PageHeader>

      {isLoading && <LoadingPanel />}
      {error && <ErrorPanel error={error} />}

      {data && (
        <>
          <div className="mt-7 grid gap-6 sm:grid-cols-2 xl:mr-9 xl:grid-cols-4">
            {data.metrics.map((metric) => (
              <MetricCard key={metric.label} {...metric} />
            ))}
          </div>

          <div className="mt-7 grid gap-6 xl:grid-cols-[minmax(0,1fr)_380px]">
            <Card className="p-[22px]">
              <CardTitle>Restaurant engagement</CardTitle>
              <p className="mt-2 text-[15px] text-muted">Views and menu clicks over the last 7 days</p>
              <EngagementChart days={data.engagement} />
            </Card>

            <Card className="p-[22px]">
              <CardTitle>Menu performance</CardTitle>
              <MenuPerformance items={data.menu_performance} />
            </Card>
          </div>

          <Card className="mt-[30px] p-[22px]">
            <CardTitle>Quick actions</CardTitle>
            <div className="mt-5 grid gap-5 md:grid-cols-3 md:gap-[30px] xl:mr-6">
              {quickActions.map((action) => {
                const body = (
                  <>
                    <span className="block text-[17px] font-semibold">{action.title}</span>
                    <span className="mt-2 block text-[13px] text-muted">{action.description}</span>
                    <span className="mt-5 inline-flex items-center gap-1 text-sm font-semibold text-forest">
                      Open <ArrowRightIcon size={13} />
                    </span>
                  </>
                );
                const classes = 'block rounded-xl bg-canvas px-4 py-4 text-left transition-colors hover:bg-mint';

                return action.to ? (
                  <Link key={action.title} to={action.to} className={classes}>
                    {body}
                  </Link>
                ) : (
                  <button key={action.title} type="button" onClick={action.onClick} className={classes}>
                    {body}
                  </button>
                );
              })}
            </div>
          </Card>
        </>
      )}
    </>
  );
}
