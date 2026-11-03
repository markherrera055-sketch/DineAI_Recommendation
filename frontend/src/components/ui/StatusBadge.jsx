import { cn } from '../../lib/cn';

const tones = {
  pending: 'bg-[#fff4d6] text-[#8a5a00]',
  approved: 'bg-mint text-forest',
  rejected: 'bg-danger-soft text-danger',
  suspended: 'bg-[#eceeed] text-ink',
};

/** Account status pill. `label` comes from Laravel ("Approved", "Active", "Pending review", …). */
export default function StatusBadge({ status, label, className }) {
  return (
    <span className={cn('inline-flex h-6 items-center gap-1.5 rounded-full px-2.5 text-xs font-semibold whitespace-nowrap', tones[status], className)}>
      <span className="size-1.5 rounded-full bg-current" aria-hidden="true" />
      {label}
    </span>
  );
}
