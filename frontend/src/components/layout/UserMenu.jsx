import { useEffect, useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router';
import { useAuth } from '../../context/AuthContext';
import { useNotice } from '../../context/NoticeContext';
import { LEARNED_PREFERENCES_PATH, PERSONALIZATION_PATH, ROLES, shortName } from '../../lib/roles';
import { cn } from '../../lib/cn';
import { useInstallApp } from '../pwa/InstallApp';
import { ChevronDownIcon, GearIcon, InstallIcon, LogOutIcon, SparkleIcon } from '../ui/Icons';

export function Avatar({ name }) {
  return (
    <span className="flex size-[38px] shrink-0 items-center justify-center rounded-full bg-mint text-sm font-semibold text-forest">
      {(name?.trim()[0] ?? '?').toUpperCase()}
    </span>
  );
}

export default function UserMenu({ className, compact = false }) {
  const { user, logout } = useAuth();
  const { notify } = useNotice();
  const navigate = useNavigate();
  const [open, setOpen] = useState(false);
  const [isLoggingOut, setIsLoggingOut] = useState(false);
  const containerRef = useRef(null);
  const { canInstall, install, installHelp } = useInstallApp();

  useEffect(() => {
    if (!open) return undefined;

    const close = (event) => {
      if (event.type === 'keydown' && event.key !== 'Escape') return;
      if (event.type === 'mousedown' && containerRef.current?.contains(event.target)) return;
      setOpen(false);
    };

    document.addEventListener('mousedown', close);
    document.addEventListener('keydown', close);
    return () => {
      document.removeEventListener('mousedown', close);
      document.removeEventListener('keydown', close);
    };
  }, [open]);

  async function handleLogout() {
    setIsLoggingOut(true);
    try {
      await logout();
      // Clearing the user already makes the route guard redirect; the toast outlives that redirect.
      notify('You have been logged out.', 'success');
      navigate('/login', { replace: true });
    } catch {
      notify('Logging out failed. Please try again.');
      setIsLoggingOut(false);
    }
  }

  if (!user) return null;

  return (
    <div ref={containerRef} className={cn('relative', className)}>
      <button
        type="button"
        onClick={() => setOpen((value) => !value)}
        aria-haspopup="menu"
        aria-expanded={open}
        aria-label={compact ? `Account menu for ${user.name}` : undefined}
        className={cn(
          'flex items-center rounded-full',
          // Compact: just the avatar, floating over a full-screen map.
          compact ? 'bg-white p-1 shadow-md shadow-ink/15 ring-1 ring-line hover:bg-mint' : 'gap-2.5 py-1 pr-2 pl-1 hover:bg-canvas',
        )}
      >
        <Avatar name={user.name} />
        {!compact && (
          <>
            <span className="hidden max-w-[140px] truncate text-sm font-semibold sm:inline">{shortName(user.name)}</span>
            <ChevronDownIcon size={14} className="text-muted" />
          </>
        )}
      </button>

      {open && (
        <div role="menu" className="absolute right-0 z-40 mt-2 w-64 rounded-xl border border-line bg-white p-2 shadow-lg shadow-ink/10">
          <div className="border-b border-line px-3 pt-2 pb-3">
            <p className="truncate text-sm font-semibold">{user.name}</p>
            <p className="truncate text-[13px] text-muted">{user.email}</p>
            <span className="mt-2 inline-flex rounded-full bg-mint px-2 py-0.5 text-[11px] font-semibold text-forest">{user.role_label}</span>
          </div>
          {user.role === ROLES.customer && (
            <Link
              to={PERSONALIZATION_PATH}
              role="menuitem"
              onClick={() => setOpen(false)}
              className="mt-1 flex w-full items-center gap-2 rounded-lg px-3 py-2.5 text-sm font-medium text-ink hover:bg-canvas"
            >
              <GearIcon size={16} className="text-forest" />
              Food preferences
            </Link>
          )}
          {user.role === ROLES.customer && (
            <Link
              to={LEARNED_PREFERENCES_PATH}
              role="menuitem"
              onClick={() => setOpen(false)}
              className="mt-1 flex w-full items-center gap-2 rounded-lg px-3 py-2.5 text-sm font-medium text-ink hover:bg-canvas"
            >
              <SparkleIcon size={16} className="text-forest" />
              What DineAI learned
            </Link>
          )}
          {(user.role === ROLES.customer || user.role === ROLES.restaurantOwner) && user.status === 'approved' && (
            <Link
              to={user.role === ROLES.customer ? '/account' : '/owner/account'}
              role="menuitem"
              onClick={() => setOpen(false)}
              className="mt-1 flex w-full items-center gap-2 rounded-lg px-3 py-2.5 text-sm font-medium text-ink hover:bg-canvas"
            >
              <GearIcon size={16} className="text-forest" />
              Account settings
            </Link>
          )}
          {user.role === ROLES.admin && (
            <Link
              to="/admin/account"
              role="menuitem"
              onClick={() => setOpen(false)}
              className="mt-1 flex w-full items-center gap-2 rounded-lg px-3 py-2.5 text-sm font-medium text-ink hover:bg-canvas"
            >
              <GearIcon size={16} className="text-forest" />
              Account settings
            </Link>
          )}
          {canInstall && (
            <button
              type="button"
              role="menuitem"
              onClick={() => {
                setOpen(false);
                install();
              }}
              className="mt-1 flex w-full items-center gap-2 rounded-lg px-3 py-2.5 text-sm font-medium text-ink hover:bg-canvas"
            >
              <InstallIcon size={16} className="text-forest" />
              Install app
            </button>
          )}
          <button
            type="button"
            role="menuitem"
            onClick={handleLogout}
            disabled={isLoggingOut}
            className="mt-1 flex w-full items-center gap-2 rounded-lg px-3 py-2.5 text-sm font-medium text-ink hover:bg-canvas disabled:opacity-60"
          >
            <LogOutIcon size={16} className="text-forest" />
            {isLoggingOut ? 'Logging out…' : 'Log out'}
          </button>
        </div>
      )}
      {/* Outside the menu, so the iOS instructions stay open after the menu closes. */}
      {installHelp}
    </div>
  );
}
