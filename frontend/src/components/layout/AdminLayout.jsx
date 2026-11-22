import { useState } from 'react';
import { NavLink, useNavigate } from 'react-router';
import { useAuth } from '../../context/AuthContext';
import { useNotice } from '../../context/NoticeContext';
import { cn } from '../../lib/cn';
import { ActivityIcon, ClipboardIcon, GearIcon, GridIcon, ListIcon, LogOutIcon, ShieldIcon, StarIcon, StoreIcon, TagIcon, UsersIcon } from '../ui/Icons';
import Logo from '../ui/Logo';
import PageOutlet from './PageOutlet';
import UserMenu from './UserMenu';

const SIDEBAR_ITEMS = [
  { label: 'Dashboard', icon: GridIcon, to: '/admin/dashboard' },
  { label: 'Restaurant Applications', icon: ClipboardIcon, to: '/admin/applications' },
  { label: 'Restaurants', icon: StoreIcon, to: '/admin/restaurants' },
  { label: 'Menu Items', icon: ListIcon, to: '/admin/menu-items' },
  { label: 'Reviews & Moderation', icon: StarIcon, to: '/admin/reviews' },
  { label: 'Customers', icon: UsersIcon, to: '/admin/customers' },
  { label: 'Restaurant Owners', icon: UsersIcon, to: '/admin/owners' },
  { label: 'Food Categories', icon: TagIcon, to: '/admin/food-categories' },
  { label: 'Activity Logs', icon: ActivityIcon, to: '/admin/activity-logs' },
  { label: 'Authentication Logs', icon: ShieldIcon, to: '/admin/authentication-logs' },
  { label: 'Account Settings', icon: GearIcon, to: '/admin/account' },
];

function useLogout() {
  const { logout } = useAuth();
  const { notify } = useNotice();
  const navigate = useNavigate();
  const [isLoggingOut, setIsLoggingOut] = useState(false);

  async function handleLogout() {
    setIsLoggingOut(true);
    try {
      await logout();
      notify('You have been logged out.', 'success');
      navigate('/login', { replace: true });
    } catch {
      notify('Logging out failed. Please try again.');
      setIsLoggingOut(false);
    }
  }

  return { handleLogout, isLoggingOut };
}

export default function AdminLayout() {
  const { handleLogout, isLoggingOut } = useLogout();
  const sidebarLink = ({ isActive }) =>
    cn(
      'flex h-11 w-full items-center gap-4 rounded-lg px-[14px] text-left text-sm text-ink transition-colors hover:bg-canvas',
      isActive && 'bg-mint font-semibold text-forest hover:bg-mint',
    );
  const compactLink = ({ isActive }) =>
    cn(
      'flex h-10 shrink-0 items-center gap-2 rounded-full border border-line bg-white px-4 text-[13px] whitespace-nowrap text-ink',
      isActive && 'border-transparent bg-mint font-semibold text-forest',
    );

  return (
    <div className="min-h-screen bg-canvas">
      {/* Header and sidebar stay in place while the page scrolls. */}
      <header className="sticky top-0 z-30 flex print:hidden h-[calc(76px_+_env(safe-area-inset-top))] items-center border-b border-line/70 bg-white px-4 pt-[env(safe-area-inset-top)] sm:px-8">
        <Logo to="/admin/dashboard" />
        <span className="ml-3 hidden rounded-full bg-forest px-2.5 py-1 text-[11px] font-semibold tracking-wide text-lime uppercase sm:inline">System admin</span>
        <UserMenu className="ml-auto xl:mr-[54px]" />
      </header>

      <div className="flex">
        <aside className="hidden print:hidden w-[260px] shrink-0 flex-col overflow-y-auto bg-white px-4 pt-[30px] pb-8 lg:sticky lg:top-[76px] lg:flex lg:h-[calc(100vh-76px)] lg:self-start">
          <p className="px-3 text-xs font-semibold tracking-wide text-muted uppercase">Administration</p>
          <nav aria-label="Administration" className="mt-[22px] space-y-2">
            {SIDEBAR_ITEMS.map((item) => (
              <NavLink key={item.to} to={item.to} className={sidebarLink}>
                <item.icon size={16} className="text-forest" />
                {item.label}
              </NavLink>
            ))}
          </nav>
          <button
            type="button"
            onClick={handleLogout}
            disabled={isLoggingOut}
            className="mt-6 flex h-11 w-full items-center gap-4 rounded-lg border-t border-line px-[14px] pt-1 text-left text-sm text-ink hover:bg-canvas disabled:opacity-60"
          >
            <LogOutIcon size={16} className="text-forest" />
            {isLoggingOut ? 'Logging out…' : 'Logout'}
          </button>
        </aside>

        {/* `isolate` keeps page z-indexes (e.g. Leaflet map panes) beneath the sticky header. */}
        <main className="isolate min-w-0 flex-1 px-4 pt-6 pb-[calc(4rem_+_env(safe-area-inset-bottom))] sm:px-8 lg:pt-9 lg:pr-12 lg:pl-[34px]">
          <nav aria-label="Administration (compact)" className="print:hidden -mx-4 mb-6 no-scrollbar flex gap-2 overflow-x-auto px-4 pb-1 sm:-mx-8 sm:px-8 lg:hidden">
            {SIDEBAR_ITEMS.map((item) => (
              <NavLink key={item.to} to={item.to} className={compactLink}>
                <item.icon size={14} className="text-forest" />
                {item.label}
              </NavLink>
            ))}
          </nav>
          <PageOutlet />
        </main>
      </div>
    </div>
  );
}
