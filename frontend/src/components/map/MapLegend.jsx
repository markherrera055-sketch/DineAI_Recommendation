import { useState } from 'react';
import { cn } from '../../lib/cn';
import { ChevronDownIcon } from '../ui/Icons';

function PinSwatch({ color }) {
  return (
    <svg viewBox="0 0 28 36" width="13" height="17" aria-hidden="true" className="shrink-0">
      <path d="M14 35s12-11.3 12-20.5a12 12 0 0 0-24 0C2 23.7 14 35 14 35z" fill={color} stroke="#fff" strokeWidth="2" />
      <circle cx="14" cy="14" r="4" fill="#fff" />
    </svg>
  );
}

const ITEMS = [
  {
    label: 'Your location',
    swatch: <span className="mx-px size-3 shrink-0 rounded-full border-2 border-white bg-gps shadow-[0_0_0_3px_rgb(37_99_235/0.25)]" />,
  },
  { label: 'Restaurant', swatch: <PinSwatch color="var(--color-forest)" /> },
  { label: 'Selected restaurant', swatch: <PinSwatch color="var(--color-tangerine)" /> },
  {
    label: 'Road route',
    swatch: (
      <svg width="16" height="6" viewBox="0 0 16 6" aria-hidden="true" className="shrink-0">
        <path d="M1.5 3h13" stroke="var(--color-route)" strokeOpacity="0.88" strokeWidth="2.5" strokeLinecap="round" />
      </svg>
    ),
  },
];

const startsOpen = () => typeof window !== 'undefined' && window.matchMedia('(min-width: 640px)').matches;

/** What each marker and line on the Explore Map means. Collapsed by default on phones. */
export default function MapLegend({ className }) {
  const [open, setOpen] = useState(startsOpen);

  return (
    <div className={cn('pointer-events-auto rounded-xl bg-white/95 text-[12px] shadow-md shadow-ink/10 ring-1 ring-line backdrop-blur', className)}>
      <button
        type="button"
        onClick={() => setOpen((isOpen) => !isOpen)}
        aria-expanded={open}
        className="flex w-full items-center justify-between gap-3 px-3 py-2 font-semibold text-ink"
      >
        Legend
        <ChevronDownIcon size={13} className={cn('text-muted transition-transform', open ? 'rotate-180' : '')} />
      </button>
      {open && (
        <ul className="space-y-1.5 px-3 pb-2.5">
          {ITEMS.map((item) => (
            <li key={item.label} className="flex items-center gap-2 text-ink">
              <span className="flex w-4 justify-center">{item.swatch}</span>
              {item.label}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
