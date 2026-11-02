import { cn } from '../../lib/cn';

const tones = {
  mint: 'bg-mint text-forest',
  lime: 'bg-lime text-forest',
  white: 'bg-white text-forest',
  outline: 'border border-line bg-white text-forest',
};

export default function Badge({ tone = 'mint', className, ...props }) {
  return (
    <span
      {...props}
      className={cn('inline-flex h-[30px] items-center rounded-full px-[10px] text-xs font-semibold whitespace-nowrap', tones[tone], className)}
    />
  );
}

/** Marks content as illustrative so sample values are never mistaken for real data. */
export function SampleTag({ label = 'Sample data', className }) {
  return (
    <span
      title="Illustrative content for the DineAI UI prototype — not real measurements."
      className={cn(
        'inline-flex h-[26px] items-center gap-1.5 rounded-full border border-dashed border-tangerine/60 bg-[#fff6ef] px-2.5 text-[11px] font-semibold tracking-wide whitespace-nowrap text-[#a14b14] uppercase',
        className,
      )}
    >
      <span className="size-1.5 rounded-full bg-tangerine" aria-hidden="true" />
      {label}
    </span>
  );
}
