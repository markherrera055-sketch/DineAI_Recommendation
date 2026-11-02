import { cn } from '../../lib/cn';
import { CheckIcon } from '../ui/Icons';

/** Emoji illustrations keyed by the category slugs seeded in the backend. */
const CATEGORY_EMOJIS = {
  'filipino-food': '🍲',
  chicken: '🍗',
  seafood: '🦐',
  pork: '🥓',
  beef: '🥩',
  'noodles-and-pasta': '🍜',
  'rice-meals': '🍚',
  vegetables: '🥦',
  'healthy-food': '🥗',
  desserts: '🍰',
  snacks: '🍟',
  'cafe-and-drinks': '☕',
};

/** A multi-select tile. Clicking toggles the category on or off. */
export default function CategoryCard({ category, selected, onToggle }) {
  return (
    <button
      type="button"
      aria-pressed={selected}
      onClick={() => onToggle(category.id)}
      className={cn(
        'relative flex flex-col items-center justify-center gap-3 rounded-2xl border-2 px-3 py-6 text-center transition-all',
        selected ? 'border-forest bg-mint shadow-sm shadow-forest/10' : 'border-transparent bg-white hover:-translate-y-0.5 hover:border-sage',
      )}
    >
      <span
        className={cn(
          'absolute top-3 right-3 flex size-6 items-center justify-center rounded-full border transition-colors',
          selected ? 'border-forest bg-forest text-white' : 'border-line bg-white text-transparent',
        )}
        aria-hidden="true"
      >
        <CheckIcon size={14} />
      </span>
      <span
        className={cn('flex size-16 items-center justify-center rounded-full text-[34px] transition-colors', selected ? 'bg-lime' : 'bg-canvas')}
        aria-hidden="true"
      >
        {CATEGORY_EMOJIS[category.slug] ?? '🍽️'}
      </span>
      <span className={cn('text-sm font-semibold', selected ? 'text-forest' : 'text-ink')}>{category.name}</span>
    </button>
  );
}
