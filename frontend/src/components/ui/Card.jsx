import { cn } from '../../lib/cn';

export default function Card({ as: Component = 'div', bordered = true, className, ...props }) {
  return <Component {...props} className={cn('rounded-2xl bg-white', bordered && 'border border-line', className)} />;
}

export function CardTitle({ as: Component = 'h2', className, ...props }) {
  return <Component {...props} className={cn('text-[22px] leading-tight font-bold tracking-tight', className)} />;
}
