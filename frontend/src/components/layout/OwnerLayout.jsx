import { NavLink } from 'react-router';
import { cn } from '../../lib/cn';
import { ArrowUpRightIcon, GearIcon, GridIcon, ListIcon, StarIcon, TargetIcon } from '../ui/Icons';
import Logo from '../ui/Logo';
import PageOutlet from './PageOutlet';
import UserMenu from './UserMenu';

const SIDEBAR_ITEMS = [
  { label: 'Overview', icon: GridIcon, to: '/owner/dashboard' },
  { label: 'Restaurant & menu', icon: ListIcon, to: '/owner/restaurant' },
  { label: 'Reviews & feedback', icon: StarIcon, to: '/owner/reviews' },
  { label: 'Customer insights', icon: TargetIcon, to: '/owner/insights' },
  { label: 'Performance & ROI', icon: ArrowUpRightIcon, to: '/owner/performance' },
  { label: 'Account settings', icon: GearIcon, to: '/owner/account' },
];

export default function OwnerLayout() {
  const sidebarLink = ({ isActive }) =>
    cn(
      'flex h-11 w-full items-center gap-[18px] rounded-lg px-[14px] text-left text-sm text-ink transition-colors hover:bg-canvas',
      isActive && 'bg-mint font-semibold text-forest hover:bg-mint',
    );
  const compactLink = ({ isActive }) =>
    cn(
      'flex h-10 shrink-0 items-center gap-2 rounded-full border border-line bg-white px-4 text-[13px] whitespace-nowrap text-ink',
      isActive && 'border-transparent bg-mint font-semibold text-forest',
    );

  return (
    <div className="min-h-screen bg-canvas">
      <header className="flex h-[calc(76px_+_env(safe-area-inset-top))] items-center bg-white px-4 pt-[env(safe-area-inset-top)] sm:px-8">
        <Logo to="/owner/dashboard" />
        <span className="ml-3 hidden rounded-full bg-mint px-2.5 py-1 text-[11px] font-semibold tracking-wide text-forest uppercase sm:inline">Restaurant owner</span>
        <UserMenu className="ml-auto xl:mr-[54px]" />
      </header>

      <div className="flex">
        <aside className="hidden min-h-[calc(100vh-76px)] w-[248px] shrink-0 bg-white px-4 pt-[30px] lg:block">
          <p className="px-3 text-xs font-semibold tracking-wide text-muted uppercase">Restaurant space</p>
          <nav aria-label="Restaurant space" className="mt-[22px] space-y-3">
            {SIDEBAR_ITEMS.map((item) => (
              <NavLink key={item.to} to={item.to} className={sidebarLink}>
                <item.icon size={16} className="text-forest" />
                {item.label}
              </NavLink>
            ))}
          </nav>
        </aside>

        <main className="min-w-0 flex-1 px-4 pt-6 pb-[calc(4rem_+_env(safe-area-inset-bottom))] sm:px-8 lg:pt-9 lg:pr-16 lg:pl-[34px]">
          {/* Compact sidebar for tablet and mobile. */}
          <nav aria-label="Restaurant space (compact)" className="-mx-4 mb-6 no-scrollbar flex gap-2 overflow-x-auto px-4 pb-1 sm:-mx-8 sm:px-8 lg:hidden">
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
