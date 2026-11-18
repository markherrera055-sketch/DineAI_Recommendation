import { Link, Navigate, Outlet, useLocation } from 'react-router';
import { useAuth } from '../context/AuthContext';
import {
  ACCOUNT_STATUS_PATH,
  homePathFor,
  homePathForUser,
  isApproved,
  needsPersonalization,
  PERSONALIZATION_PATH,
  ROLE_LABELS,
} from '../lib/roles';
import Button from '../components/ui/Button';
import Logo from '../components/ui/Logo';
import { FullPageLoader } from '../components/ui/PageStates';

/**
 * Only signed-in users with the given role may see the nested routes.
 * The API enforces the same rule with the `role:` middleware.
 */
export function RequireRole({ role }) {
  const { user, isLoading } = useAuth();
  const location = useLocation();

  if (isLoading) return <FullPageLoader />;

  if (!user) {
    return <Navigate to="/login" replace state={{ from: location.pathname + location.hash }} />;
  }

  if (user.role !== role) {
    return <AccessDenied requiredRole={role} currentRole={user.role} />;
  }

  return <Outlet />;
}

/** Any signed-in user, whatever their role or account status. */
export function RequireUser() {
  const { user, isLoading } = useAuth();
  const location = useLocation();

  if (isLoading) return <FullPageLoader />;
  if (!user) return <Navigate to="/login" replace state={{ from: location.pathname + location.hash }} />;

  return <Outlet />;
}

/**
 * Pending, rejected and suspended accounts are sent to their status page.
 * Must be nested inside <RequireRole>. Laravel's `approved` middleware enforces the same rule.
 */
export function RequireApproved() {
  const { user } = useAuth();

  if (!isApproved(user)) return <Navigate to={ACCOUNT_STATUS_PATH} replace />;

  return <Outlet />;
}

/**
 * Customers who haven't finished food preference onboarding are sent there first.
 * Must be nested inside <RequireRole>, so a user is always present.
 */
export function RequirePreferences() {
  const { user } = useAuth();

  if (needsPersonalization(user)) return <Navigate to={PERSONALIZATION_PATH} replace />;

  return <Outlet />;
}

/** Login and registration are only for signed-out visitors. */
export function GuestOnly() {
  const { user, isLoading } = useAuth();

  if (isLoading) return <FullPageLoader />;
  if (user) return <Navigate to={homePathForUser(user)} replace />;

  return <Outlet />;
}

function AccessDenied({ requiredRole, currentRole }) {
  return (
    <div className="flex min-h-screen flex-col items-center justify-center bg-canvas px-4 text-center">
      <Logo to={homePathFor(currentRole)} />
      <div className="mt-8 max-w-md rounded-2xl border border-line bg-white px-8 py-10">
        <p className="text-sm font-semibold text-tangerine">403 · Access restricted</p>
        <h1 className="mt-2 text-2xl font-bold">This page isn’t available for your account</h1>
        <p className="mt-3 text-[15px] text-muted">
          It is only for <strong className="text-ink">{ROLE_LABELS[requiredRole]}</strong> accounts. You’re signed in as a{' '}
          {ROLE_LABELS[currentRole]}.
        </p>
        <Button as={Link} to={homePathFor(currentRole)} className="mt-6">
          Go to my home page
        </Button>
      </div>
    </div>
  );
}
