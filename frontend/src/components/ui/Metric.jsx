import { cn } from '../../lib/cn';
import Card from './Card';

export function MetricCard({ label, value, note }) {
  return (
    <Card className="flex min-h-[134px] flex-col px-[18px] pt-5 pb-5">
      <p className="text-[13px] text-muted">{label}</p>
      <p className="mt-3 text-[30px] leading-none font-bold tracking-tight">{value}</p>
      <p className="mt-auto pt-3 text-[13px] font-semibold text-forest">{note}</p>
    </Card>
  );
}

const fills = {
  forest: 'bg-forest',
  orange: 'bg-tangerine',
  lime: 'bg-lime',
};

/** Horizontal bar used for menu performance and the engagement funnel. */
export function ProgressBar({ percent, tone = 'forest', className, label }) {
  const clamped = Math.max(0, Math.min(100, percent));

  return (
    <div
      role="meter"
      aria-label={label}
      aria-valuemin={0}
      aria-valuemax={100}
      aria-valuenow={Math.round(clamped)}
      className={cn('overflow-hidden rounded-full bg-mint', className)}
    >
      <div className={cn('h-full rounded-full', fills[tone])} style={{ width: `${Math.max(clamped, 4)}%` }} />
    </div>
  );
}
