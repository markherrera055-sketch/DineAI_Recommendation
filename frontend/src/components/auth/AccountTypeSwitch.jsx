import { Link } from 'react-router';
import { cn } from '../../lib/cn';

/** Only these two account types can be self-registered. Admin access is never offered here. */
const ACCOUNT_TYPES = [
  { value: 'customer', to: '/register', title: 'Customer', description: 'Discover food and get recommendations.', emoji: '🍽️' },
  {
    value: 'restaurant-owner',
    to: '/register/restaurant-owner',
    title: 'Restaurant Owner',
    description: 'List your restaurant after admin approval.',
    emoji: '🏪',
  },
];

export default function AccountTypeSwitch({ current }) {
  return (
    <nav aria-label="Account type" className="grid gap-3 sm:grid-cols-2">
      {ACCOUNT_TYPES.map((type) => {
        const selected = current === type.value;
        return (
          <Link
            key={type.value}
            to={type.to}
            replace
            aria-current={selected ? 'page' : undefined}
            className={cn(
              'flex items-start gap-3 rounded-xl border p-4 transition-colors',
              selected ? 'border-forest bg-mint' : 'border-line bg-white hover:border-sage',
            )}
          >
            <span className="text-lg" aria-hidden="true">
              {type.emoji}
            </span>
            <span>
              <span className="block text-sm font-semibold">{type.title}</span>
              <span className="mt-1 block text-[13px] text-muted">{type.description}</span>
            </span>
          </Link>
        );
      })}
    </nav>
  );
}
