import { cn } from '../../lib/cn';

const variants = {
  primary: 'bg-forest text-white hover:bg-forest-deep disabled:bg-forest/60',
  lime: 'bg-lime text-forest hover:bg-lime-deep',
  outline: 'border border-forest bg-white text-forest hover:bg-mint',
  ghost: 'text-forest hover:bg-mint',
};

const sizes = {
  sm: 'h-9 px-4 text-[13px]',
  md: 'h-[42px] px-5 text-sm',
  lg: 'h-12 px-6 text-[15px]',
};

/**
 * Shared button. Pass `as={Link}` (with `to`) to render a router link styled as a button.
 */
export default function Button({ as: Component = 'button', variant = 'primary', size = 'md', block = false, className, ...props }) {
  const typeProps = Component === 'button' ? { type: props.type ?? 'button' } : {};

  return (
    <Component
      {...typeProps}
      {...props}
      className={cn(
        'inline-flex items-center justify-center gap-1.5 rounded-lg font-semibold transition-colors disabled:cursor-not-allowed',
        variants[variant],
        sizes[size],
        block && 'w-full',
        className,
      )}
    />
  );
}
