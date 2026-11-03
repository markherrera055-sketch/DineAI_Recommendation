import { Link, Outlet, useLocation } from 'react-router';
import { useNotice } from '../../context/NoticeContext';
import { cn } from '../../lib/cn';
import { ArrowUpRightIcon, GearIcon, GridIcon, ListIcon, StarIcon, TargetIcon } from '../ui/Icons';
import Logo from '../ui/Logo';
import UserMenu from './UserMenu';

/** Sidebar entries. Items without `to` are UI previews that aren't built yet. */
const SIDEBAR_ITEMS = [
  { label: 'Overview', icon: GridIcon, to: '/owner/dashboard', activeOn: '/owner/dashboard' },
  { label: 'Menu management', icon: ListIcon, to: '/owner/restaurant', activeOn: '/owner/restaurant' },
  { label: 'Reviews & feedback', icon: StarIcon },
  { label: 'Customer insights', icon: TargetIcon, to: '/owner/insights#customer-insights' },
  { label: 'Performance & ROI', icon: ArrowUpRightIcon, to: '/owner/insights', activeOn: '/owner/insights' },
  { label: 'Settings', icon: GearIcon },
];

/** The header links differ per screen in the mockups. */
const HEADER_ITEMS = {
  '/owner/dashboard': [
    { label: 'Owner dashboard', to: '/owner/dashboard', active: true },
    { label: 'Menu management', to: '/owner/restaurant' },
    { label: 'Insights', to: '/owner/insights' },
  ],
  '/owner/insights': [
    { label: 'Performance & ROI', to: '/owner/insights', active: true },
    { label: 'Menu management', to: '/owner/restaurant' },
    { label: 'Customer insights', to: '/owner/insights#customer-insights' },
  ],
};

function NavEntry({ item, className, activeClassName, children }) {
  const { notifyPreview } = useNotice();
  const classes = cn(className, item.active && activeClassName);

  if (!item.to) {
    return (
      <button type="button" className={classes} onClick={() => notifyPreview(item.label)}>
        {children}
      </button>
    );
  }

  return (
    <Link to={item.to} className={classes} aria-current={item.active ? 'page' : undefined}>
      {children}
    </Link>
  );
}

export default function OwnerLayout() {
  const { pathname } = useLocation();
  const headerItems = HEADER_ITEMS[pathname] ?? HEADER_ITEMS['/owner/dashboard'];
  const sidebarItems = SIDEBAR_ITEMS.map((item) => ({ ...item, active: item.activeOn === pathname }));

  return (
    <div className="min-h-screen bg-canvas">
      <header className="flex h-[76px] items-center bg-white px-4 sm:px-8">
        <Logo to="/owner/dashboard" />
        <nav aria-label="Owner" className="ml-auto hidden items-center gap-10 md:flex">
          {headerItems.map((item) => (
            <NavEntry key={item.label} item={item} className="text-sm whitespace-nowrap text-ink hover:text-forest" activeClassName="font-semibold">
              {item.label}
            </NavEntry>
          ))}
        </nav>
        <UserMenu className="ml-auto md:ml-10 xl:mr-[54px] xl:ml-[68px]" />
      </header>

      <div className="flex">
        <aside className="hidden min-h-[calc(100vh-76px)] w-[248px] shrink-0 bg-white px-4 pt-[30px] lg:block">
          <p className="px-3 text-xs font-semibold tracking-wide text-muted uppercase">Restaurant space</p>
          <nav aria-label="Restaurant space" className="mt-[22px] space-y-3">
            {sidebarItems.map((item) => (
              <NavEntry
                key={item.label}
                item={item}
                className="flex h-11 w-full items-center gap-[18px] rounded-lg px-[14px] text-left text-sm text-ink transition-colors hover:bg-canvas"
                activeClassName="bg-mint font-semibold text-forest hover:bg-mint"
              >
                <item.icon size={16} className="text-forest" />
                {item.label}
              </NavEntry>
            ))}
          </nav>
        </aside>

        <main className="min-w-0 flex-1 px-4 pt-6 pb-16 sm:px-8 lg:pt-9 lg:pr-16 lg:pl-[34px]">
          {/* Compact sidebar for tablet and mobile. */}
          <nav aria-label="Restaurant space (compact)" className="-mx-4 mb-6 flex gap-2 overflow-x-auto px-4 pb-1 sm:-mx-8 sm:px-8 lg:hidden">
            {sidebarItems.map((item) => (
              <NavEntry
                key={item.label}
                item={item}
                className="flex h-10 shrink-0 items-center gap-2 rounded-full border border-line bg-white px-4 text-[13px] whitespace-nowrap text-ink"
                activeClassName="border-transparent bg-mint font-semibold text-forest"
              >
                <item.icon size={14} className="text-forest" />
                {item.label}
              </NavEntry>
            ))}
          </nav>
          <Outlet />
        </main>
      </div>
    </div>
  );
}
