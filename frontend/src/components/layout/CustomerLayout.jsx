import { Link, Outlet, useLocation } from 'react-router';
import { useNotice } from '../../context/NoticeContext';
import { cn } from '../../lib/cn';
import Logo from '../ui/Logo';
import UserMenu from './UserMenu';

function NavItems({ className }) {
  const { notifyPreview } = useNotice();
  const { pathname } = useLocation();
  const item = 'whitespace-nowrap text-sm text-ink transition-colors hover:text-forest';
  // The mockups keep "Discover" highlighted across the customer area, except on the map.
  const isExplore = pathname.startsWith('/explore');

  return (
    <nav aria-label="Customer" className={className}>
      <Link to="/discover" className={cn(item, !isExplore && 'font-semibold')} aria-current={isExplore ? undefined : 'page'}>
        Discover
      </Link>
      <Link to="/explore" className={cn(item, isExplore && 'font-semibold')} aria-current={isExplore ? 'page' : undefined}>
        Explore map
      </Link>
      <button type="button" className={item} onClick={() => notifyPreview('Favorites')}>
        Favorites
      </button>
    </nav>
  );
}

export default function CustomerLayout() {
  return (
    <div className="min-h-screen bg-canvas">
      <header className="bg-white">
        <div className="flex h-[76px] items-center px-4 sm:px-8">
          <Logo to="/discover" withTagline />
          <NavItems className="ml-auto hidden items-center gap-[46px] md:flex" />
          <UserMenu className="ml-auto md:ml-12 xl:mr-[100px] xl:ml-[150px]" />
        </div>
        <NavItems className="flex gap-6 overflow-x-auto border-t border-line px-4 py-3 sm:px-8 md:hidden" />
      </header>

      <main className="mx-auto w-full max-w-[1440px] px-4 pt-8 pb-28 sm:px-8 lg:px-16 lg:pt-[38px]">
        <Outlet />
      </main>
    </div>
  );
}
