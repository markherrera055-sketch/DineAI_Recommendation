import { useCallback, useEffect, useRef } from 'react';
import { useLocation, useNavigate } from 'react-router';
import LoginForm from '../../components/auth/LoginForm';
import RegisterForm from '../../components/auth/RegisterForm';
import { SparkleIcon } from '../../components/ui/Icons';
import Logo from '../../components/ui/Logo';
import { cn } from '../../lib/cn';

/** Matches --auth-slide-duration in index.css. */
const SLIDE_MS = 650;

/**
 * One page for /login and /register: a fixed-size card holding both forms side by side.
 *
 * Wide screens: a green side panel slides across the card to reveal the other form, while
 * the card itself stays put. Narrow screens: the forms slide horizontally inside the card.
 * The URL follows the visible form, so links, redirects and the back button keep working
 * (App.jsx mounts this as a layout route for both paths, so switching never remounts it).
 * Both forms stay mounted; the hidden one is `inert` so it can't be focused or submitted.
 */
export default function AuthPage() {
  const { pathname, state } = useLocation();
  const navigate = useNavigate();
  const mode = pathname.startsWith('/register') ? 'register' : 'login';
  const isRegister = mode === 'register';
  const card = useRef(null);
  const shownMode = useRef(mode);

  // The button that was pressed slides out of reach, so move focus to the new form's title.
  useEffect(() => {
    if (shownMode.current === mode) return undefined;
    shownMode.current = mode;
    const timer = setTimeout(() => {
      card.current?.querySelector(`[data-auth-panel="${mode}"] [data-auth-heading]`)?.focus({ preventScroll: true });
    }, SLIDE_MS);
    return () => clearTimeout(timer);
  }, [mode]);

  // Keep `state.from` (where a signed-out visitor was heading) across switches.
  const showLogin = useCallback(() => navigate('/login', { state }), [navigate, state]);
  const showRegister = useCallback(() => navigate('/register', { state }), [navigate, state]);

  return (
    <div className="relative flex min-h-screen flex-col bg-canvas">
      <header className="absolute inset-x-0 top-0 flex h-[76px] items-center bg-white px-4 sm:px-8">
        <Logo to="/" withTagline />
      </header>

      {/* Equal top and bottom padding (header height + gap) keeps the card centered on the screen. */}
      <main className="flex flex-1 items-center justify-center px-4 py-[100px] sm:px-8">
        <div
          ref={card}
          data-mode={mode}
          className="auth-slider w-full max-w-[440px] rounded-2xl border border-line bg-white shadow-xl shadow-ink/[0.07] min-[56rem]:max-w-[860px]"
        >
          <div className="auth-forms">
            <div className="auth-track">
              <section data-auth-panel="login" className="auth-panel" inert={isRegister} aria-label="Log in">
                <LoginForm onSwitch={showRegister} />
              </section>
              <section data-auth-panel="register" className="auth-panel" inert={!isRegister} aria-label="Create an account">
                <RegisterForm onSwitch={showLogin} />
              </section>
            </div>
          </div>

          <div className="auth-overlay">
            <div className="auth-overlay-inner">
              <OverlayPanel
                className="auth-overlay-panel--welcome"
                active={isRegister}
                eyebrow="Already a member?"
                title="Welcome Back"
                actionLabel="Log in"
                onAction={showLogin}
                note="Restaurant owner? Owner accounts are created by the DineAI administrator. Log in with the details you were given."
              >
                Log in to see your recommendations, favorites and reviews.
              </OverlayPanel>
              <OverlayPanel
                className="auth-overlay-panel--join"
                active={!isRegister}
                eyebrow="New to DineAI?"
                title="Create an Account"
                actionLabel="Register"
                onAction={showRegister}
              >
                Get restaurant and dish recommendations that match your taste, budget, and location around Oriental Mindoro.
              </OverlayPanel>
            </div>
          </div>
        </div>
      </main>
    </div>
  );
}

function OverlayPanel({ className, active, eyebrow, title, children, note, actionLabel, onAction }) {
  return (
    <div className={cn('auth-overlay-panel', className)} inert={!active}>
      <p className="flex items-center gap-2 text-sm font-semibold text-lime">
        <SparkleIcon size={16} />
        {eyebrow}
      </p>
      <h2 className="mt-4 text-[30px] leading-tight font-bold tracking-tight">{title}</h2>
      <p className="mt-3 max-w-[300px] text-[15px] leading-relaxed text-white/80">{children}</p>
      <button type="button" onClick={onAction} className="auth-overlay-button mt-8 h-12 min-w-[168px] rounded-lg border border-white/80 px-8 text-[15px] font-semibold text-white">
        {actionLabel}
      </button>
      {note && <p className="mt-8 max-w-[300px] text-[13px] leading-relaxed text-white/60">{note}</p>}
    </div>
  );
}
