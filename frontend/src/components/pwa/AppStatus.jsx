import usePwa from '../../hooks/usePwa';
import { dismissUpdate } from '../../lib/pwa';
import { WifiOffIcon, XIcon } from '../ui/Icons';

/**
 * Connection and update notices, pinned above the bottom edge (and above the customer tab bar).
 *   - Offline: says plainly that nothing loads or gets sent, so no action seems to succeed.
 *   - Update: a new version was deployed while this page was open; reloading picks it up.
 */
export default function AppStatus() {
  const { online, updateReady } = usePwa();

  return (
    <div
      role="status"
      aria-live="polite"
      className="pointer-events-none fixed inset-x-0 bottom-[calc(var(--app-bottom-inset)_+_0.75rem)] z-50 flex flex-col items-center gap-2 px-4"
    >
      {!online && (
        <div className="pointer-events-auto flex max-w-xl items-start gap-3 rounded-xl bg-ink px-4 py-3 text-sm text-white shadow-lg shadow-ink/20">
          <WifiOffIcon size={18} className="mt-px shrink-0 text-lime" />
          <span>
            <strong className="font-semibold">You’re offline.</strong> DineAI can’t load new information, and nothing you submit is sent until
            you reconnect.
          </span>
        </div>
      )}

      {online && updateReady && (
        <div className="pointer-events-auto flex max-w-xl items-center gap-3 rounded-xl bg-forest py-2 pr-2 pl-4 text-sm text-white shadow-lg shadow-forest/25">
          <span>A new version of DineAI is available.</span>
          <button
            type="button"
            onClick={() => window.location.reload()}
            className="h-9 shrink-0 rounded-lg bg-lime px-3.5 text-[13px] font-semibold text-forest hover:bg-lime-deep"
          >
            Reload
          </button>
          <button
            type="button"
            onClick={dismissUpdate}
            aria-label="Dismiss update notice"
            className="flex size-9 shrink-0 items-center justify-center rounded-lg text-white/80 hover:bg-white/10 hover:text-white"
          >
            <XIcon size={16} />
          </button>
        </div>
      )}
    </div>
  );
}
