import { useEffect } from 'react';
import { useLocation } from 'react-router';
import Badge, { SampleTag } from '../../components/ui/Badge';
import Card, { CardTitle } from '../../components/ui/Card';
import { ProgressBar } from '../../components/ui/Metric';
import { ErrorPanel, LoadingPanel, PageHeader } from '../../components/ui/PageStates';
import { useNotice } from '../../context/NoticeContext';
import { useSampleData } from '../../hooks/useSampleData';

const numberFormat = new Intl.NumberFormat('en-PH');

export default function Insights() {
  const { notifyPreview } = useNotice();
  const { hash } = useLocation();
  const { data, error, isLoading } = useSampleData('/api/owner/insights');

  // Support the "Customer insights" links, which point at a section of this page.
  useEffect(() => {
    if (data && hash) document.getElementById(hash.slice(1))?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }, [data, hash]);

  const topValue = data ? Math.max(...data.funnel.map((step) => step.value)) : 1;

  return (
    <>
      <PageHeader title="Performance & ROI" subtitle="Understand discovery, customer interest, and measurable outcomes.">
        <div className="flex flex-wrap items-center gap-2 xl:mt-1 xl:mr-9">
          <SampleTag />
          <button
            type="button"
            onClick={() => notifyPreview('Changing the reporting period')}
            className="flex h-[30px] min-w-[145px] items-center rounded-full border border-line bg-white px-3 text-xs font-semibold text-forest hover:border-sage"
          >
            {data?.period ?? 'Last 30 days'}
          </button>
        </div>
      </PageHeader>

      {isLoading && <LoadingPanel />}
      {error && <ErrorPanel error={error} />}

      {data && (
        <>
          <div className="mt-8 grid gap-6 xl:grid-cols-[520px_minmax(0,1fr)]">
            <Card className="p-[22px]">
              <CardTitle>Engagement funnel</CardTitle>
              <ul className="mt-5 space-y-5">
                {data.funnel.map((step) => (
                  <li key={step.label} className="grid grid-cols-[minmax(0,130px)_1fr_auto] items-center gap-x-4 sm:grid-cols-[150px_minmax(0,210px)_50px] sm:gap-x-[30px]">
                    <span className="text-sm font-semibold">{step.label}</span>
                    <ProgressBar percent={(step.value / topValue) * 100} tone={step.tone} label={`${step.label}: ${step.value}`} className="h-3" />
                    <span className="text-[15px] font-semibold">{step.value}</span>
                  </li>
                ))}
              </ul>
            </Card>

            <Card className="p-[22px]">
              <CardTitle>ROI tracking</CardTitle>
              <div className="mt-6 grid gap-6 sm:grid-cols-[minmax(0,1fr)_auto] sm:gap-10 xl:pr-24">
                <div>
                  <p className="text-sm text-muted">Attributed financial benefit</p>
                  <p className="mt-2 text-[30px] leading-tight font-bold text-forest">{data.roi.attributed_benefit}</p>
                  <p className="mt-2 text-xs text-muted">Example value entered by restaurant</p>
                </div>
                <div>
                  <p className="text-sm text-muted">Campaign cost</p>
                  <p className="mt-2 text-[28px] leading-tight font-bold">{data.roi.campaign_cost}</p>
                  <Badge className="mt-2 min-w-[130px]">Illustrative data</Badge>
                </div>
              </div>
            </Card>
          </div>

          <Card className="mt-6 p-[22px]">
            <CardTitle>ROI calculation</CardTitle>
            <p className="mt-4 rounded-xl bg-mint px-6 py-5 text-base font-semibold text-forest sm:text-lg">{data.roi.formula}</p>
            <p className="mt-5 px-1 text-[15px] font-semibold sm:px-6 sm:text-base">{data.roi.example}</p>
            <p className="mt-5 text-[13px] text-muted">
              Views and clicks alone are not revenue; use attributable financial benefit and recorded costs. Figures shown are illustrative.
            </p>
          </Card>

          <Card id="customer-insights" className="mt-6 scroll-mt-6 p-[22px]">
            <CardTitle>Customer preference insights</CardTitle>
            <div className="mt-5 grid gap-[22px] sm:grid-cols-2 xl:mr-6 xl:grid-cols-4">
              {data.preferences.map((insight) => (
                <div key={insight.label} className="rounded-xl bg-canvas px-4 py-4">
                  <p className="text-sm text-muted">{insight.label}</p>
                  <p className="mt-3 text-lg font-bold">{insight.value}</p>
                  <p className="mt-3 text-xs text-muted">Based on sample activity data</p>
                </div>
              ))}
            </div>
          </Card>

          <p className="sr-only">
            Funnel totals: {data.funnel.map((step) => `${step.label} ${numberFormat.format(step.value)}`).join(', ')}.
          </p>
        </>
      )}
    </>
  );
}
