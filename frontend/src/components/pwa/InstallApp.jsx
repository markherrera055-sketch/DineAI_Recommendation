import { useCallback, useState } from 'react';
import { useNotice } from '../../context/NoticeContext';
import usePwa from '../../hooks/usePwa';
import { cn } from '../../lib/cn';
import { promptInstall } from '../../lib/pwa';
import Button from '../ui/Button';
import Dialog from '../ui/Dialog';
import { InstallIcon, PlusSquareIcon, ShareIosIcon } from '../ui/Icons';

/**
 * Install flow shared by every "Install app" control. Installing is always the user's choice:
 * nothing opens by itself.
 *   - Android / desktop Chrome and Edge: the browser's own install dialog.
 *   - iPhone / iPad: step-by-step "Add to Home Screen" instructions (iOS has no install dialog).
 *   - Already installed, or a browser that can't install: `canInstall` is false, render nothing.
 *
 * Render `installHelp` somewhere that stays mounted (it is the iOS instructions dialog).
 */
// eslint-disable-next-line react-refresh/only-export-components
export function useInstallApp() {
  const { installMode } = usePwa();
  const { notify } = useNotice();
  const [helpOpen, setHelpOpen] = useState(false);

  const install = useCallback(async () => {
    if (installMode === 'ios') {
      setHelpOpen(true);
      return;
    }
    const outcome = await promptInstall();
    if (outcome === 'accepted') notify('Installing DineAI. You’ll find it on your home screen or in your apps.', 'success');
  }, [installMode, notify]);

  return {
    canInstall: installMode === 'prompt' || installMode === 'ios',
    install,
    installHelp: <IosInstallDialog open={helpOpen} onClose={() => setHelpOpen(false)} />,
  };
}

/** "Install app" button; renders nothing when installing isn't possible or already done. */
export function InstallAppButton({ className, variant = 'outline', size = 'md', children = 'Install app' }) {
  const { canInstall, install, installHelp } = useInstallApp();
  if (!canInstall) return null;

  return (
    <>
      <Button variant={variant} size={size} onClick={install} className={className}>
        <InstallIcon size={16} />
        {children}
      </Button>
      {installHelp}
    </>
  );
}

/** A small invitation card (landing page). Hidden when installing isn't possible or already done. */
export function InstallAppCallout({ className }) {
  const { canInstall, install, installHelp } = useInstallApp();
  if (!canInstall) return null;

  return (
    <div className={cn('flex max-w-xl items-center gap-4 rounded-2xl border border-line bg-white p-4', className)}>
      <img src="/icons/icon-192.png" alt="" width="48" height="48" className="size-12 shrink-0 rounded-xl" />
      <div className="min-w-0 flex-1">
        <p className="font-semibold text-ink">Get the DineAI app</p>
        <p className="text-[13px] text-muted">Open DineAI from your home screen, full screen, like any other app.</p>
      </div>
      <Button size="sm" onClick={install} className="shrink-0">
        <InstallIcon size={15} />
        Install
      </Button>
      {installHelp}
    </div>
  );
}

function Step({ number, children }) {
  return (
    <li className="flex gap-3">
      <span className="flex size-7 shrink-0 items-center justify-center rounded-full bg-mint text-[13px] font-bold text-forest">{number}</span>
      <span className="pt-0.5 text-[15px] text-ink">{children}</span>
    </li>
  );
}

function IosInstallDialog({ open, onClose }) {
  // Chrome, Edge and Firefox on iOS also use WebKit; since iOS 16.4 their Share menu can add
  // to the Home Screen too, but Safari is the reliable path.
  const otherBrowser = typeof navigator !== 'undefined' && /CriOS|FxiOS|EdgiOS|OPiOS/.test(navigator.userAgent);

  return (
    <Dialog
      open={open}
      onClose={onClose}
      title="Install DineAI on your iPhone or iPad"
      description="Add DineAI to your Home Screen to open it full screen, like an app."
      footer={<Button onClick={onClose}>Got it</Button>}
    >
      <ol className="space-y-4">
        <Step number={1}>
          {otherBrowser ? (
            <>
              Open <strong>{window.location.host}</strong> in <strong>Safari</strong>. (In Chrome or Edge on iOS 16.4 or later you can also use
              their Share button.)
            </>
          ) : (
            <>
              Tap the <strong>Share</strong> button <ShareIosIcon size={17} className="mb-0.5 inline text-forest" /> in Safari’s toolbar.
            </>
          )}
        </Step>
        {otherBrowser && (
          <Step number={2}>
            Tap the <strong>Share</strong> button <ShareIosIcon size={17} className="mb-0.5 inline text-forest" />.
          </Step>
        )}
        <Step number={otherBrowser ? 3 : 2}>
          Scroll down and tap <strong>Add to Home Screen</strong> <PlusSquareIcon size={17} className="mb-0.5 inline text-forest" />.
        </Step>
        <Step number={otherBrowser ? 4 : 3}>
          Tap <strong>Add</strong>. DineAI appears on your Home Screen.
        </Step>
      </ol>
    </Dialog>
  );
}
