import { NavLink, useMatch } from 'react-router';
import { cn } from '../../lib/cn';
import Logo from '../ui/Logo';
import PageOutlet from './PageOutlet';
import UserMenu from './UserMenu';

const NAV_ITEMS = [
  { label: 'Discover', to: '/discover' },
  { label: 'Restaurants', to: '/restaurants' },
  { label: 'Explore map', to: '/explore' },
  { label: 'Favorites', to: '/favorites' },
  { label: 'Assistant', to: '/chatbot' },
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

export default function CustomerLayout() {
  // The assistant is an app-style screen: it fills the viewport and only its panels scroll.
  const fitScreen = useMatch('/chatbot') != null;

  return (
    <div className={cn('bg-canvas', fitScreen ? 'flex h-dvh flex-col' : 'min-h-screen')}>
      <header className={cn('shrink-0 bg-white', fitScreen && 'border-b border-line')}>
        <div className="flex h-[76px] items-center px-4 sm:px-8">
          <Logo to="/discover" withTagline />
          <NavItems className="ml-auto hidden items-center gap-8 lg:flex xl:gap-[42px]" />
          <UserMenu className="ml-auto lg:ml-10 xl:mr-[60px] xl:ml-[90px]" />
        </div>
        <NavItems className="flex gap-6 overflow-x-auto border-t border-line px-4 py-3 sm:px-8 lg:hidden" />
      </header>

      <main
        className={cn(
          'w-full',
          // The assistant runs edge to edge, like a chat app; other pages keep the page gutter.
          fitScreen ? 'flex min-h-0 flex-1 flex-col' : 'mx-auto max-w-[1440px] px-4 pt-8 pb-28 sm:px-8 lg:px-16 lg:pt-[38px]',
        )}
      >
        <PageOutlet />
      </main>
    </div>
  );
}
