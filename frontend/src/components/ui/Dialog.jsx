import { useEffect, useId, useRef } from 'react';
import { cn } from '../../lib/cn';
import Button from './Button';

/**
 * Modal built on the native <dialog> element, which traps focus and closes on Escape.
 * Clicking the backdrop also closes it unless `busy`.
 */
export default function Dialog({ open, onClose, title, description, busy = false, children, footer, className }) {
  const ref = useRef(null);
  const titleId = useId();

  useEffect(() => {
    const dialog = ref.current;
    if (open && !dialog.open) dialog.showModal();
    if (!open && dialog.open) dialog.close();
  }, [open]);

  return (
    <dialog
      ref={ref}
      aria-labelledby={titleId}
      onCancel={(event) => {
        event.preventDefault();
        if (!busy) onClose();
      }}
      onClick={(event) => event.target === ref.current && !busy && onClose()}
      className={cn(
        // Reset text styles: dialogs are often opened from table cells that use whitespace-nowrap.
        'm-auto w-[calc(100%-2rem)] max-w-md rounded-2xl bg-white p-0 text-left font-normal whitespace-normal text-ink shadow-xl backdrop:bg-ink/40 backdrop:backdrop-blur-[2px]',
        className,
      )}
    >
      {open && (
        <div className="p-6">
          <h2 id={titleId} className="text-xl font-bold tracking-tight">
            {title}
          </h2>
          {description && <div className="mt-2 text-sm text-muted">{description}</div>}
          {children && <div className="mt-5">{children}</div>}
          <div className="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">{footer}</div>
        </div>
      )}
    </dialog>
  );
}

/** A yes/no confirmation. `tone="danger"` styles the confirm button for destructive actions. */
export function ConfirmDialog({ open, onClose, onConfirm, title, description, confirmLabel, busyLabel, busy, tone = 'primary', children }) {
  return (
    <Dialog
      open={open}
      onClose={onClose}
      title={title}
      description={description}
      busy={busy}
      footer={
        <>
          <Button variant="outline" onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button
            onClick={onConfirm}
            disabled={busy}
            className={tone === 'danger' ? 'bg-danger hover:bg-danger/90 disabled:bg-danger/60' : undefined}
          >
            {busy ? busyLabel : confirmLabel}
          </Button>
        </>
      }
    >
      {children}
    </Dialog>
  );
}
