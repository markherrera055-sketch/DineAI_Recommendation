import { cn } from '../../lib/cn';
import { CheckIcon } from './Icons';

/**
 * Multi-select chips (food categories, dish attributes). `value` is an array of option values.
 */
export default function ChipGroup({ label, hint, options, value, onChange, error, className }) {
  const toggle = (optionValue) => onChange(value.includes(optionValue) ? value.filter((item) => item !== optionValue) : [...value, optionValue]);

  return (
    <fieldset className={className}>
      {label && <legend className="mb-1.5 text-sm font-semibold text-ink">{label}</legend>}
      {hint && <p className="-mt-1 mb-2 text-[13px] text-muted">{hint}</p>}
      <div className="flex flex-wrap gap-2">
        {options.map((option) => {
          const selected = value.includes(option.value);
          return (
            <button
              key={option.value}
              type="button"
              aria-pressed={selected}
              onClick={() => toggle(option.value)}
              className={cn(
                'inline-flex h-9 items-center gap-1.5 rounded-full border px-3.5 text-[13px] font-medium transition-colors',
                selected ? 'border-forest bg-forest text-white' : 'border-line bg-white text-ink hover:bg-mint',
              )}
            >
              {selected && <CheckIcon size={13} />}
              {option.label}
            </button>
          );
        })}
      </div>
      {error && <p className="mt-1.5 text-[13px] text-danger">{error}</p>}
    </fieldset>
  );
}
