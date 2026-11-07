import { cn } from '../../lib/cn';
import { XIcon } from '../ui/Icons';

/**
 * A floating map button. The text label is always available to screen readers and is shown
 * from the `sm` breakpoint up, so on phones the controls shrink to icons and cover less map.
 */
export function MapControlButton({ icon: Icon, label, active = false, iconOnly = false, className, children, ...props }) {
  return (
    <button
      type="button"
      title={label}
      className={cn(
        'inline-flex h-9 min-w-9 items-center justify-center gap-1.5 rounded-lg px-2.5 text-[13px] font-semibold shadow-md shadow-ink/10 ring-1 transition-colors disabled:cursor-not-allowed disabled:opacity-50',
        active ? 'bg-forest text-white ring-forest hover:bg-forest-deep' : 'bg-white text-forest ring-line hover:bg-mint',
        className,
      )}
      {...props}
    >
      {Icon && <Icon size={15} className="shrink-0" />}
      <span className={iconOnly ? 'sr-only' : 'sr-only sm:not-sr-only'}>{label}</span>
      {children}
    </button>
  );
}

/** A short message floating over the map, e.g. Street View guidance or "no imagery here". */
export function MapNotice({ tone = 'info', children, onDismiss, dismissLabel = 'Dismiss' }) {
  return (
    <div
      role={tone === 'error' ? 'alert' : 'status'}
      className={cn(
        'pointer-events-auto flex max-w-md items-start gap-2.5 rounded-xl px-3.5 py-2.5 text-[13px] shadow-md shadow-ink/10 ring-1',
        tone === 'error' ? 'bg-danger-soft text-danger ring-danger/20' : tone === 'active' ? 'bg-forest text-white ring-forest' : 'bg-white text-ink ring-line',
      )}
    >
      <div className="min-w-0 flex-1">{children}</div>
      {onDismiss && (
        <button type="button" onClick={onDismiss} aria-label={dismissLabel} title={dismissLabel} className="-m-1 shrink-0 rounded p-1 opacity-80 hover:opacity-100">
          <XIcon size={14} />
        </button>
      )}
    </div>
  );
}
