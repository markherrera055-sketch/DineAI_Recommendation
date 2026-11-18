import { cn } from '../../lib/cn';
import { evaluatePassword } from '../../lib/passwordPolicy';
import { CheckIcon } from './Icons';

const LEVELS = {
  weak: { label: 'Weak', segments: 1, bar: 'bg-danger', text: 'text-danger' },
  medium: { label: 'Medium', segments: 2, bar: 'bg-tangerine', text: 'text-[#b45309]' },
  strong: { label: 'Strong', segments: 3, bar: 'bg-forest', text: 'text-forest' },
};

/**
 * Strength meter and requirement checklist shown under a new-password field. Updates as
 * the user types. Laravel validates the same rules (plus the breach check) on submit.
 * `compact` shows the requirements as short chips (used on the fixed-size sign-up card).
 */
export default function PasswordStrength({ password, email, className, compact = false }) {
  const { checks, strength, issue } = evaluatePassword(password, email);
  const level = strength ? LEVELS[strength] : null;

  if (compact) {
    return (
      <div className={className}>
        <div className="flex items-center gap-3">
          <div className="grid flex-1 grid-cols-3 gap-1.5" aria-hidden="true">
            {[1, 2, 3].map((segment) => (
              <span
                key={segment}
                className={cn('h-1.5 rounded-full transition-colors duration-300', level && segment <= level.segments ? level.bar : 'bg-line')}
              />
            ))}
          </div>
          <p className={cn('shrink-0 text-xs font-semibold whitespace-nowrap', level ? level.text : 'text-muted')} aria-live="polite">
            {level ? `${level.label} password` : 'Password strength'}
          </p>
        </div>
        <ul className="mt-2 flex flex-wrap gap-1.5" aria-label="Password requirements">
          {checks.map((check) => (
            <li
              key={check.id}
              title={check.label}
              className={cn(
                'flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs font-medium transition-colors',
                check.met ? 'border-forest/25 bg-mint text-forest' : 'border-line bg-canvas text-muted',
              )}
            >
              {check.met && <CheckIcon size={10} aria-hidden="true" />}
              {check.short}
              <span className="sr-only">{`: ${check.label}${check.met ? ' (met)' : ' (not met yet)'}`}</span>
            </li>
          ))}
        </ul>
        {issue && <p className="mt-1.5 text-xs font-medium text-danger">{issue}</p>}
      </div>
    );
  }

  return (
    <div className={cn('rounded-xl border border-line bg-canvas px-4 py-3', className)}>
      <div className="flex items-center gap-3">
        <div className="grid flex-1 grid-cols-3 gap-1.5" aria-hidden="true">
          {[1, 2, 3].map((segment) => (
            <span
              key={segment}
              className={cn('h-1.5 rounded-full transition-colors duration-300', level && segment <= level.segments ? level.bar : 'bg-line')}
            />
          ))}
        </div>
        <p className={cn('shrink-0 text-right text-[13px] font-semibold whitespace-nowrap', level ? level.text : 'text-muted')} aria-live="polite">
          {level ? `${level.label} password` : 'Password strength'}
        </p>
      </div>

      <ul className="mt-3 grid gap-x-4 gap-y-1.5 text-[13px] sm:grid-cols-2" aria-label="Password requirements">
        {checks.map((check) => (
          <li key={check.id} className={cn('flex items-center gap-2 transition-colors', check.met ? 'text-forest' : 'text-muted')}>
            <span
              className={cn(
                'flex size-4 shrink-0 items-center justify-center rounded-full border transition-colors',
                check.met ? 'border-forest bg-forest text-white' : 'border-line bg-white',
              )}
              aria-hidden="true"
            >
              {check.met && <CheckIcon size={10} strokeWidth={3} />}
            </span>
            <span>
              {check.label}
              <span className="sr-only">{check.met ? ' (met)' : ' (not met yet)'}</span>
            </span>
          </li>
        ))}
      </ul>

      {issue && <p className="mt-2.5 text-[13px] font-medium text-danger">{issue}</p>}
      <p className="mt-2.5 text-xs text-muted">We also check new passwords against known data breaches.</p>
    </div>
  );
}
