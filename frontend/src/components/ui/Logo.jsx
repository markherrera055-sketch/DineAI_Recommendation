import { Link } from 'react-router';
import { cn } from '../../lib/cn';

export default function Logo({ to = '/', withTagline = false, className }) {
  return (
    <div className={cn('flex shrink-0 items-center gap-4', className)}>
      <Link to={to} className="tap-target text-[22px] leading-none font-bold tracking-tight" aria-label="DineAI home">
        <span className="text-forest">Dine</span>
        <span className="text-tangerine">AI</span>
      </Link>
      {withTagline && <span className="hidden text-xs text-muted sm:inline">Food that fits you.</span>}
    </div>
  );
}
