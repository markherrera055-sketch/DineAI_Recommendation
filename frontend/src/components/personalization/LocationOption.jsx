import { cn } from '../../lib/cn';

function PinIcon({ className }) {
  return (
    <svg width={18} height={18} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" className={className}>
      <path d="M12 21s-7-6.2-7-11.5a7 7 0 0 1 14 0C19 14.8 12 21 12 21z" />
      <circle cx="12" cy="9.5" r="2.5" />
    </svg>
  );
}

/** One municipality in the multi-select location group; tapping toggles it. */
export default function LocationOption({ option, selected, onToggle }) {
  return (
    <button
      type="button"
      aria-pressed={selected}
      onClick={() => onToggle(option.value)}
      className={cn(
        'flex items-center gap-3 rounded-xl border-2 px-4 py-3.5 text-left transition-colors',
        selected ? 'border-forest bg-forest text-white' : 'border-transparent bg-white text-ink hover:border-sage',
      )}
    >
      <span className={cn('flex size-9 shrink-0 items-center justify-center rounded-full', selected ? 'bg-lime text-forest' : 'bg-mint text-forest')}>
        <PinIcon />
      </span>
      <span>
        <span className="block text-[15px] font-semibold">{option.label}</span>
        <span className={cn('block text-xs', selected ? 'text-white/75' : 'text-muted')}>Oriental Mindoro</span>
      </span>
    </button>
  );
}
