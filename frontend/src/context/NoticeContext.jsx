import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { cn } from '../lib/cn';

const NoticeContext = createContext(null);

/**
 * Lightweight toast used for success messages and for telling users that a
 * control is a UI-only preview, so nothing appears to work when it doesn't.
 */
export function NoticeProvider({ children }) {
  const [notice, setNotice] = useState(null);
  const timer = useRef(null);

  const notify = useCallback((message, tone = 'info') => {
    clearTimeout(timer.current);
    setNotice({ message, tone, id: Date.now() });
    timer.current = setTimeout(() => setNotice(null), 4200);
  }, []);

  const notifyPreview = useCallback(
    (feature) => notify(`${feature} is a UI preview in this prototype and isn’t connected yet.`, 'preview'),
    [notify],
  );

  useEffect(() => () => clearTimeout(timer.current), []);

  const value = useMemo(() => ({ notify, notifyPreview }), [notify, notifyPreview]);

  return (
    <NoticeContext.Provider value={value}>
      {children}
      <div aria-live="polite" role="status" className="pointer-events-none fixed inset-x-0 top-[88px] z-50 flex justify-center px-4">
        {notice && (
          <div
            key={notice.id}
            className={cn(
              'pointer-events-auto flex max-w-xl items-start gap-3 rounded-xl px-5 py-3 text-sm shadow-lg shadow-ink/10',
              notice.tone === 'success' && 'bg-forest text-white',
              notice.tone === 'preview' && 'border border-tangerine/40 bg-[#fff6ef] text-[#8a3f0f]',
              notice.tone === 'info' && 'bg-ink text-white',
            )}
          >
            <span>{notice.message}</span>
            <button
              type="button"
              onClick={() => setNotice(null)}
              className="-mr-1 shrink-0 rounded px-1 opacity-70 hover:opacity-100"
              aria-label="Dismiss notification"
            >
              ×
            </button>
          </div>
        )}
      </div>
    </NoticeContext.Provider>
  );
}

// eslint-disable-next-line react-refresh/only-export-components
export function useNotice() {
  const context = useContext(NoticeContext);
  if (!context) throw new Error('useNotice must be used inside <NoticeProvider>.');
  return context;
}
