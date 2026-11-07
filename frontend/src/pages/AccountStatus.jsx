import { useState } from 'react';
import { Navigate } from 'react-router';
import UserMenu from '../components/layout/UserMenu';
import Button from '../components/ui/Button';
import Card from '../components/ui/Card';
import { ClockIcon, ShieldIcon } from '../components/ui/Icons';
import Logo from '../components/ui/Logo';
import { ErrorPanel, LoadingPanel } from '../components/ui/PageStates';
import StatusBadge from '../components/ui/StatusBadge';
import { useAuth } from '../context/AuthContext';
import { useNotice } from '../context/NoticeContext';
import { useApiData } from '../hooks/useApiData';
import { formatDate } from '../lib/format';
import { homePathForUser, isApproved, ROLES, STATUSES } from '../lib/roles';

const OWNER_MESSAGES = {
  [STATUSES.pending]: {
    title: 'Your application is under review',
    body: 'Your restaurant registration is currently under review. Our system administrator will review your application. You will be able to access your restaurant dashboard once your application has been approved.',
  },
  [STATUSES.rejected]: {
    title: 'Your application was not approved',
    body: 'A DineAI administrator reviewed your restaurant registration and could not approve it. The reason is shown below.',
  },
  [STATUSES.suspended]: {
    title: 'Your account is suspended',
    body: 'A DineAI administrator has temporarily suspended your account. Your restaurant and menu are kept, but they are hidden from customers and the restaurant dashboard is locked until the account is reactivated.',
  },
};

const SUSPENDED_MESSAGE = {
  title: 'Your account is suspended',
  body: 'A DineAI administrator has temporarily suspended your account, so DineAI features are unavailable for now. Your data is kept and access returns once the account is reactivated.',
};

function Detail({ label, children }) {
  return (
    <div className="py-3 sm:grid sm:grid-cols-[180px_1fr] sm:gap-4">
      <dt className="text-[13px] font-semibold text-muted">{label}</dt>
      <dd className="mt-1 text-[15px] text-ink sm:mt-0">{children || '—'}</dd>
    </div>
  );
}

function OwnerApplication() {
  const { data, error, isLoading } = useApiData('/api/owner/application-status');
  const application = data?.data;

  if (isLoading && !application) return <LoadingPanel />;
  if (error) return <ErrorPanel error={error} />;

  const message = OWNER_MESSAGES[application.status] ?? OWNER_MESSAGES[STATUSES.pending];
  const restaurant = application.restaurant;

  return (
    <>
      <StatusHero status={application.status} label={application.status_label} message={message} />

      {application.status === STATUSES.rejected && application.rejection_reason && (
        <Card className="mt-6 border-danger/25 bg-danger-soft p-5 sm:p-6">
          <h2 className="text-sm font-bold text-danger">Reason from the administrator</h2>
          <p className="mt-2 text-[15px] whitespace-pre-line text-ink">{application.rejection_reason}</p>
        </Card>
      )}

      <Card className="mt-6 p-5 sm:p-6">
        <h2 className="text-lg font-bold tracking-tight">Your application</h2>
        <dl className="mt-2 divide-y divide-line">
          <Detail label="Status">
            <StatusBadge status={application.status} label={application.status_label} />
          </Detail>
          <Detail label="Submitted">{formatDate(application.submitted_at)}</Detail>
          {application.approved_at && <Detail label="Approved">{formatDate(application.approved_at)}</Detail>}
          <Detail label="Restaurant">{restaurant?.name}</Detail>
          <Detail label="Municipality">{restaurant?.municipality_label}</Detail>
          <Detail label="Address">{restaurant?.address}</Detail>
          <Detail label="Restaurant contact">{restaurant?.contact_number}</Detail>
          <Detail label="Owner contact">{application.contact_number}</Detail>
        </dl>
      </Card>
    </>
  );
}

function StatusHero({ status, label, message }) {
  const Icon = status === STATUSES.pending ? ClockIcon : ShieldIcon;

  return (
    <div className="relative overflow-hidden rounded-3xl bg-forest px-6 py-9 text-white sm:px-10 sm:py-11">
      <div className="pointer-events-none absolute -top-16 -right-10 size-56 rounded-full bg-lime/20" aria-hidden="true" />
      <div className="relative max-w-2xl">
        <span className="inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-xs font-semibold text-lime">
          <Icon size={14} />
          {label}
        </span>
        <h1 className="mt-4 text-[28px] leading-tight font-bold tracking-tight sm:text-[34px]">{message.title}</h1>
        <p className="mt-3 text-base leading-relaxed text-white/85 sm:text-lg">{message.body}</p>
      </div>
    </div>
  );
}

/**
 * Where accounts that aren't approved land. Laravel blocks every protected API for
 * them; this page only explains why and lets them check again.
 */
export default function AccountStatus() {
  const { user, refreshUser } = useAuth();
  const { notify } = useNotice();
  const [isChecking, setIsChecking] = useState(false);

  if (isApproved(user)) return <Navigate to={homePathForUser(user)} replace />;

  async function checkAgain() {
    setIsChecking(true);
    try {
      const fresh = await refreshUser();
      if (!isApproved(fresh)) notify(`Your account is still ${fresh.status_label.toLowerCase()}.`);
    } catch {
      notify('We couldn’t check your status. Please try again.');
    } finally {
      setIsChecking(false);
    }
  }

  return (
    <div className="min-h-screen bg-canvas">
      <header className="bg-white">
        <div className="mx-auto flex h-[76px] w-full max-w-[960px] items-center px-4 sm:px-8">
          <Logo to="/" withTagline />
          <UserMenu className="ml-auto" />
        </div>
      </header>

      <main className="mx-auto w-full max-w-[960px] px-4 pt-8 pb-20 sm:px-8 lg:pt-12">
        {user.role === ROLES.restaurantOwner ? (
          // Keyed by status so a review outcome found by "Check again" refetches the application.
          <OwnerApplication key={user.status} />
        ) : (
          <StatusHero status={user.status} label={user.status_label} message={SUSPENDED_MESSAGE} />
        )}

        <div className="mt-6 flex flex-wrap items-center gap-3">
          <Button onClick={checkAgain} disabled={isChecking}>
            {isChecking ? 'Checking…' : 'Check my status again'}
          </Button>
          <p className="text-[13px] text-muted">Questions? Contact the DineAI team that manages your area.</p>
        </div>
      </main>
    </div>
  );
}
