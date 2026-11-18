import { cn } from '../../lib/cn';
import { StarIcon } from './Icons';

/** Read-only stars for a 1–5 rating (rounded to the nearest whole star). */
export function StarDisplay({ value, size = 14, className }) {
  const filled = Math.round(value ?? 0);

  return (
    <span className={cn('inline-flex items-center gap-0.5 text-tangerine', className)} aria-label={value == null ? 'Not rated' : `${value} out of 5 stars`} role="img">
      {[1, 2, 3, 4, 5].map((star) => (
        <StarIcon key={star} size={size} className={star <= filled ? 'fill-current' : 'text-line'} />
      ))}
    </span>
  );
}

/** Radio-group star picker for writing a review. */
export function StarInput({ value, onChange, error }) {
  return (
    <fieldset>
      <legend className="mb-1.5 text-sm font-semibold text-ink">Your rating</legend>
      <div role="radiogroup" className="flex gap-1">
        {[1, 2, 3, 4, 5].map((star) => (
          <button
            key={star}
            type="button"
            role="radio"
            aria-checked={value === star}
            aria-label={`${star} star${star === 1 ? '' : 's'}`}
            onClick={() => onChange(star)}
            className="rounded p-1 text-tangerine transition-transform hover:scale-110 focus-visible:ring-2 focus-visible:ring-forest/30 focus-visible:outline-none"
          >
            <StarIcon size={26} className={star <= (value ?? 0) ? 'fill-current' : 'text-line'} />
          </button>
        ))}
      </div>
      {error && <p className="mt-1.5 text-[13px] text-danger">{error}</p>}
    </fieldset>
  );
}

/** "4.6 ★ (12)" or "New" for restaurants without reviews. */
export function RatingBadge({ rating, className }) {
  if (!rating || rating.average == null) {
    return <span className={cn('inline-flex items-center rounded-full bg-mint px-2 py-0.5 text-xs font-semibold text-forest', className)}>New · not rated yet</span>;
  }

  return (
    <span className={cn('inline-flex items-center gap-1 rounded-full bg-mint px-2 py-0.5 text-xs font-semibold text-forest', className)}>
      {rating.average.toFixed(1)} <StarIcon size={11} className="fill-current text-tangerine" />
      <span className="font-normal text-muted">({rating.count})</span>
    </span>
  );
}
