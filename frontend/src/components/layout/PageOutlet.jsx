import { Suspense } from 'react';
import { Outlet } from 'react-router';
import { LoadingPanel } from '../ui/PageStates';

/**
 * The current page inside a layout. Pages are code-split (see App.jsx), so the header and
 * sidebar stay on screen with a loading panel while a page's code downloads.
 */
export default function PageOutlet() {
  return (
    <Suspense fallback={<LoadingPanel />}>
      <Outlet />
    </Suspense>
  );
}
