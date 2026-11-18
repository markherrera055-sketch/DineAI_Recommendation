import { cn } from '../../lib/cn';

/** Friendly placeholder for lists with no records yet. */
export default function EmptyState({ icon: Icon, title, message, action, className }) {
  return (
    <div className={cn('flex flex-col items-center justify-center rounded-2xl border border-dashed border-line bg-white px-6 py-12 text-center', className)}>
      {Icon && (
        <span className="flex size-12 items-center justify-center rounded-full bg-mint text-forest">
          <Icon size={22} />
        </span>
      )}
      <h3 className="mt-4 text-lg font-bold">{title}</h3>
      {message && <p className="mt-1.5 max-w-md text-sm text-muted">{message}</p>}
      {action && <div className="mt-5">{action}</div>}
    </div>
  );
}
