import { Link } from 'react-router';
import Button from '../components/ui/Button';
import Logo from '../components/ui/Logo';

export default function NotFound() {
  return (
    <div className="flex min-h-screen flex-col items-center justify-center bg-canvas px-4 text-center">
      <Logo />
      <div className="mt-8 max-w-md rounded-2xl border border-line bg-white px-8 py-10">
        <p className="text-sm font-semibold text-tangerine">404</p>
        <h1 className="mt-2 text-2xl font-bold">Page not found</h1>
        <p className="mt-3 text-[15px] text-muted">The page you’re looking for doesn’t exist.</p>
        <Button as={Link} to="/" className="mt-6">
          Go to DineAI
        </Button>
      </div>
    </div>
  );
}
