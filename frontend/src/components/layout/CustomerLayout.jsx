import { NavLink, useMatch } from 'react-router';
import { cn } from '../../lib/cn';
import { ChatIcon, HeartIcon, MapPinIcon, SparkleIcon, StoreIcon } from '../ui/Icons';
import Logo from '../ui/Logo';
import PageOutlet from './PageOutlet';
import UserMenu from './UserMenu';

const NAV_ITEMS = [
  { label: 'Discover', to: '/discover', icon: SparkleIcon },
  { label: 'Restaurants', to: '/restaurants', icon: StoreIcon },
  { label: 'Explore map', short: 'Map', to: '/explore', icon: MapPinIcon },
  { label: 'Favorites', to: '/favorites', icon: HeartIcon },
  { label: 'Assistant', to: '/chatbot', icon: ChatIcon },
];

function NavItems({ className }) {
  const link = ({ isActive }) => cn('whitespace-nowrap text-sm text-ink transition-colors hover:text-forest', isActive && 'font-semibold text-forest');

  return (
    <nav aria-label="Customer" className={className}>
      {NAV_ITEMS.map((item) => (
        <NavLink key={item.to} to={item.to} className={link}>
          {item.label}
        </NavLink>
      ))}
    </nav>
  );
}

/** Explore map on large screens: a narrow rail of icon + label links, like a maps app. */
function NavRail() {
  return (
    <nav aria-label="Customer" className="hidden w-[84px] shrink-0 flex-col items-center gap-1 border-r border-line bg-white pt-[calc(env(safe-area-inset-top)_+_1rem)] lg:flex">
      <Logo to="/discover" className="mb-4 [&_a]:text-[17px]" />
      {NAV_ITEMS.map((item) => (
        <NavLink
          key={item.to}
          to={item.to}
          className={({ isActive }) =>
            cn('flex w-full flex-col items-center gap-1 px-1 py-2.5 text-center text-[12px] leading-tight text-ink transition-colors hover:text-forest', isActive && 'font-semibold text-forest')
          }
        >
          {({ isActive }) => (
            <>
              <span className={cn('flex size-12 items-center justify-center rounded-2xl transition-colors', isActive ? 'bg-mint text-forest ring-2 ring-forest/70' : 'hover:bg-canvas')}>
                <item.icon size={22} />
              </span>
              {item.short ?? item.label}
            </>
          )}
        </NavLink>
      ))}
    </nav>
  );
}

/** Phones and tablets: app-style tab bar at the bottom of the screen, clear of the home indicator. */
function TabBar() {
  const tab = ({ isActive }) =>
    cn(
      'flex h-16 flex-col items-center justify-center gap-1 text-[11px] leading-none font-medium text-muted transition-colors',
      isActive && 'font-semibold text-forest',
    );

  return (
    <nav
      aria-label="Customer"
      className="app-tabbar fixed inset-x-0 bottom-0 z-30 border-t border-line bg-white/95 pb-[env(safe-area-inset-bottom)] backdrop-blur supports-backdrop-filter:bg-white/85 lg:hidden"
    >
      <ul className="mx-auto grid max-w-xl grid-cols-5 px-[env(safe-area-inset-left)]">
        {NAV_ITEMS.map((item) => (
          <li key={item.to}>
            <NavLink to={item.to} className={tab}>
              {({ isActive }) => (
                <>
                  <span className={cn('flex h-7 w-12 items-center justify-center rounded-full transition-colors', isActive && 'bg-mint')}>
                    <item.icon size={20} />
                  </span>
                  {item.short ?? item.label}
                </>
              )}
            </NavLink>
          </li>
        ))}
      </ul>
    </nav>
  );
}

export default function CustomerLayout() {
  // The assistant is an app-style screen: it fills the viewport and only its panels scroll.
  const fitScreen = useMatch('/chatbot') != null;
  // The explore map fills the whole screen, with the navigation as a side rail (or the tab bar).
  const mapScreen = useMatch('/explore') != null;

  if (mapScreen) {
    return (
      <div className="flex h-dvh bg-canvas pb-[var(--app-bottom-inset)]">
        <NavRail />
        {/* `isolate` keeps the Leaflet panes beneath the account menu and the fixed tab bar. */}
        <main className="relative isolate min-w-0 flex-1">
          <PageOutlet />
        </main>
        <div className="fixed top-[calc(env(safe-area-inset-top)_+_0.75rem)] right-3 z-40">
          <UserMenu compact />
        </div>
        <TabBar />
      </div>
    );
  }

  return (
    <div
      className={cn(
        'bg-canvas',
        // pb: room for the fixed tab bar (phones/tablets) or the home indicator (larger screens).
        fitScreen ? 'flex h-dvh flex-col pb-[var(--app-bottom-inset)]' : 'min-h-screen',
      )}
    >
      <header className={cn('shrink-0 bg-white pt-[env(safe-area-inset-top)]', fitScreen && 'border-b border-line')}>
        <div className="flex h-[76px] items-center px-4 sm:px-8">
          <Logo to="/discover" withTagline />
          <NavItems className="ml-auto hidden items-center gap-8 lg:flex xl:gap-[42px]" />
          <UserMenu className="ml-auto lg:ml-10 xl:mr-[60px] xl:ml-[90px]" />
        </div>
      </header>

      <main
        className={cn(
          // `isolate` keeps page z-indexes (e.g. Leaflet map panes) beneath the fixed tab bar.
          'isolate w-full',
          // The assistant runs edge to edge, like a chat app; other pages keep the page gutter.
          fitScreen
            ? 'flex min-h-0 flex-1 flex-col'
            : 'mx-auto max-w-[1440px] px-4 pt-8 pb-[calc(7rem_+_var(--app-bottom-inset))] sm:px-8 lg:px-16 lg:pt-[38px]',
        )}
      >
        <PageOutlet />
      </main>

      <TabBar />
    </div>
  );
}
