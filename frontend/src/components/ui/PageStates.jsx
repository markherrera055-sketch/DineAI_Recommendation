import { Link } from 'react-router';
import { describeApiError } from '../../lib/api';
import Button from './Button';

export function PageHeader({ title, subtitle, children }) {
  return (
    <div className="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h1 className="text-[28px] leading-tight font-bold tracking-tight sm:text-[30px]">{title}</h1>
        {subtitle && <p className="mt-1.5 text-base text-muted sm:text-lg">{subtitle}</p>}
      </div>
      {children}
    </div>
  );
}

export function Spinner({ label = 'Loading' }) {
  return (
    <span className="inline-flex items-center gap-3 text-sm text-muted">
      <span className="size-5 animate-spin rounded-full border-2 border-mint border-t-forest" aria-hidden="true" />
      {label}
    </span>
  );
}

export function FullPageLoader() {
  return (
    <div className="flex min-h-screen items-center justify-center bg-canvas">
      <Spinner label="Loading DineAI…" />
    </div>
  );
}

export function LoadingPanel() {
  return (
    <div className="flex min-h-[320px] items-center justify-center">
      <Spinner />
    </div>
  );
}

export function ErrorPanel({
  error,
  notFoundTitle = 'Not found',
  notFoundMessage = 'The item you’re looking for isn’t in the DineAI sample data.',
  backTo,
  backLabel = 'Go back',
}) {
  const isNotFound = error?.response?.status === 404;
  const title = isNotFound ? notFoundTitle : 'We couldn’t load this page';
  const message = isNotFound ? notFoundMessage : describeApiError(error).message;

  return (
    <div className="flex min-h-[320px] flex-col items-center justify-center rounded-2xl border border-line bg-white px-6 py-12 text-center">
      <h2 className="text-xl font-bold">{title}</h2>
      <p className="mt-2 max-w-md text-sm text-muted">{message}</p>
      {backTo && (
        <Button as={Link} to={backTo} className="mt-6">
          {backLabel}
        </Button>
      )}
    </div>
  );
}
