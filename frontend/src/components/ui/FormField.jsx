import { useId, useState } from 'react';
import { cn } from '../../lib/cn';
import { EyeIcon } from './Icons';

const inputClasses =
  'h-12 w-full rounded-lg border bg-white px-4 text-[15px] text-ink placeholder:text-muted/70 transition-colors focus:outline-none focus:ring-2';

export function TextField({ label, error, hint, className, type = 'text', ...props }) {
  const id = useId();
  const [revealed, setRevealed] = useState(false);
  const isPassword = type === 'password';
  const describedBy = error ? `${id}-error` : hint ? `${id}-hint` : undefined;

  return (
    <div className={className}>
      <label htmlFor={id} className="mb-1.5 block text-sm font-semibold text-ink">
        {label}
      </label>
      <div className="relative">
        <input
          id={id}
          type={isPassword && revealed ? 'text' : type}
          aria-invalid={error ? 'true' : undefined}
          aria-describedby={describedBy}
          className={cn(
            inputClasses,
            isPassword && 'pr-12',
            error ? 'border-danger focus:ring-danger/20' : 'border-line focus:border-forest focus:ring-forest/15',
          )}
          {...props}
        />
        {isPassword && (
          <button
            type="button"
            onClick={() => setRevealed((value) => !value)}
            className="absolute inset-y-0 right-0 flex w-12 items-center justify-center text-muted hover:text-forest"
            aria-label={revealed ? 'Hide password' : 'Show password'}
          >
            <EyeIcon off={revealed} size={18} />
          </button>
        )}
      </div>
      {error ? (
        <p id={`${id}-error`} className="mt-1.5 text-[13px] text-danger">
          {error}
        </p>
      ) : (
        hint && (
          <p id={`${id}-hint`} className="mt-1.5 text-[13px] text-muted">
            {hint}
          </p>
        )
      )}
    </div>
  );
}

export function Alert({ tone = 'error', children, className }) {
  return (
    <div
      role={tone === 'error' ? 'alert' : 'status'}
      className={cn(
        'rounded-lg border px-4 py-3 text-sm',
        tone === 'error' && 'border-danger/25 bg-danger-soft text-danger',
        tone === 'success' && 'border-forest/20 bg-mint text-forest',
        className,
      )}
    >
      {children}
    </div>
  );
}

/** Shared label, hint and error wiring for the non-input fields below. */
function FieldShell({ label, error, hint, className, children }) {
  const id = useId();
  const describedBy = error ? `${id}-error` : hint ? `${id}-hint` : undefined;

  return (
    <div className={className}>
      <label htmlFor={id} className="mb-1.5 block text-sm font-semibold text-ink">
        {label}
      </label>
      {children({ id, describedBy, stateClasses: error ? 'border-danger focus:ring-danger/20' : 'border-line focus:border-forest focus:ring-forest/15' })}
      {error ? (
        <p id={`${id}-error`} className="mt-1.5 text-[13px] text-danger">
          {error}
        </p>
      ) : (
        hint && (
          <p id={`${id}-hint`} className="mt-1.5 text-[13px] text-muted">
            {hint}
          </p>
        )
      )}
    </div>
  );
}

export function SelectField({ label, error, hint, className, options, placeholder, ...props }) {
  return (
    <FieldShell label={label} error={error} hint={hint} className={className}>
      {({ id, describedBy, stateClasses }) => (
        <select id={id} aria-invalid={error ? 'true' : undefined} aria-describedby={describedBy} className={cn(inputClasses, stateClasses)} {...props}>
          {placeholder && <option value="">{placeholder}</option>}
          {options.map((option) => (
            <option key={option.value} value={option.value}>
              {option.label}
            </option>
          ))}
        </select>
      )}
    </FieldShell>
  );
}

export function TextAreaField({ label, error, hint, className, rows = 4, ...props }) {
  return (
    <FieldShell label={label} error={error} hint={hint} className={className}>
      {({ id, describedBy, stateClasses }) => (
        <textarea
          id={id}
          rows={rows}
          aria-invalid={error ? 'true' : undefined}
          aria-describedby={describedBy}
          className={cn(inputClasses, 'h-auto py-3 leading-relaxed', stateClasses)}
          {...props}
        />
      )}
    </FieldShell>
  );
}
