import { cn } from '../../lib/cn';

/** One choice in the single-select budget group. */
export default function BudgetOption({ option, selected, onSelect }) {
  return (
    <button
      type="button"
      role="radio"
      aria-checked={selected}
      onClick={() => onSelect(option.value)}
      className={cn(
        'flex h-[58px] items-center justify-center rounded-xl border-2 px-4 text-[15px] font-semibold transition-colors',
        selected ? 'border-tangerine bg-tangerine text-white shadow-sm shadow-tangerine/30' : 'border-transparent bg-white text-ink hover:border-tangerine/50',
      )}
    >
      {option.label}
    </button>
  );
}
