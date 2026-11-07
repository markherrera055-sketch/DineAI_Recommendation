import { useEffect, useId, useRef, useState } from 'react';
import { cn } from '../../lib/cn';
import { MAP_TYPES, mapTypeById } from '../../lib/mapLayers';
import { CheckIcon, ChevronDownIcon, LayersIcon } from '../ui/Icons';

/** Small preview tiles so each map type is recognisable at a glance. */
function Swatch({ type }) {
  return (
    <svg viewBox="0 0 40 40" className="size-10 shrink-0 overflow-hidden rounded-md ring-1 ring-line" aria-hidden="true">
      {type === 'roadmap' && (
        <>
          <rect width="40" height="40" fill="#F2EFE9" />
          <path d="M0 26h40M14 0v40" stroke="#fff" strokeWidth="5" />
          <path d="M0 8c10 4 18 2 40 14" stroke="#F8D26A" strokeWidth="4" fill="none" />
          <rect x="22" y="30" width="12" height="7" fill="#C8E58A" />
        </>
      )}
      {(type === 'satellite' || type === 'hybrid') && (
        <>
          <rect width="40" height="40" fill="#3E5B3A" />
          <path d="M0 30c12-6 22 4 40-6v16H0z" fill="#27455C" />
          <circle cx="12" cy="12" r="8" fill="#56774A" />
          <rect x="24" y="6" width="9" height="7" fill="#8A8573" />
        </>
      )}
      {type === 'hybrid' && (
        <>
          <path d="M0 8c10 4 18 2 40 14" stroke="#F8D26A" strokeWidth="2.5" fill="none" />
          <rect x="5" y="20" width="16" height="4" rx="1" fill="#fff" />
        </>
      )}
      {type === 'terrain' && (
        <>
          <rect width="40" height="40" fill="#E9E4D0" />
          <path d="M-2 34c8-8 14-4 20-12s16-6 24-16M-2 26c8-8 12-4 18-10s14-6 26-14M6 42c6-6 12-2 18-8s12-4 18-10" stroke="#B9A47C" strokeWidth="1.4" fill="none" />
          <path d="M0 40c10-4 24-2 40-8v8z" fill="#BFD8B0" />
        </>
      )}
    </svg>
  );
}

/** Roadmap / Satellite / Hybrid / Terrain picker. Switching only swaps tiles; the page never reloads. */
export default function MapTypeSelector({ value, onChange }) {
  const [open, setOpen] = useState(false);
  const rootRef = useRef(null);
  const menuId = useId();
  const current = mapTypeById(value);

  useEffect(() => {
    if (!open) return undefined;
    const closeOnOutside = (event) => !rootRef.current?.contains(event.target) && setOpen(false);
    const closeOnEscape = (event) => event.key === 'Escape' && setOpen(false);
    document.addEventListener('pointerdown', closeOnOutside);
    document.addEventListener('keydown', closeOnEscape);
    return () => {
      document.removeEventListener('pointerdown', closeOnOutside);
      document.removeEventListener('keydown', closeOnEscape);
    };
  }, [open]);

  const choose = (id) => {
    onChange(id);
    setOpen(false);
  };

  return (
    <div ref={rootRef} className="relative">
      <button
        type="button"
        onClick={() => setOpen((isOpen) => !isOpen)}
        aria-expanded={open}
        aria-controls={menuId}
        aria-label={`Map type: ${current.label}`}
        title="Map type"
        className="inline-flex h-9 min-w-9 items-center justify-center gap-1.5 rounded-lg bg-white px-2.5 text-[13px] font-semibold text-forest shadow-md shadow-ink/10 ring-1 ring-line hover:bg-mint"
      >
        <LayersIcon size={15} className="shrink-0" />
        <span className="hidden sm:inline">{current.label}</span>
        <ChevronDownIcon size={14} className={cn('hidden transition-transform sm:block', open && 'rotate-180')} />
      </button>

      {open && (
        <div
          id={menuId}
          role="radiogroup"
          aria-label="Map type"
          className="absolute top-full right-0 mt-2 w-60 rounded-xl bg-white p-1.5 shadow-lg shadow-ink/15 ring-1 ring-line"
        >
          {MAP_TYPES.map((type) => {
            const selected = type.id === current.id;
            return (
              <button
                key={type.id}
                type="button"
                role="radio"
                aria-checked={selected}
                onClick={() => choose(type.id)}
                className={cn('flex w-full items-center gap-3 rounded-lg p-1.5 text-left transition-colors', selected ? 'bg-mint' : 'hover:bg-canvas')}
              >
                <Swatch type={type.id} />
                <span className="min-w-0 flex-1">
                  <span className="block text-[13px] font-semibold text-ink">{type.label}</span>
                  <span className="block text-[12px] text-muted">{type.description}</span>
                </span>
                {selected && <CheckIcon size={15} className="mr-1 shrink-0 text-forest" />}
              </button>
            );
          })}
        </div>
      )}
    </div>
  );
}
