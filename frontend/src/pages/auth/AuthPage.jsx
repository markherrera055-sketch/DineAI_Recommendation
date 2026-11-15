import { useEffect, useRef } from 'react';
import { useLocation, useNavigate } from 'react-router';
import AuthLayout from '../../components/layout/AuthLayout';
import Button from '../../components/ui/Button';
import { SparkleIcon } from '../../components/ui/Icons';
import LoginForm from './Login';
import RegisterForm from './Register';

const PATHS = { login: '/login', register: '/register' };

/**
 * Login and registration share one sliding card. `/login` and `/register` are child routes of this
 * page, so switching between them slides the panels instead of remounting — typed input survives
 * the switch and the browser back button animates too. Styles live in `.auth-*` in index.css.
 */
export default function AuthPage() {
  const location = useLocation();
  const navigate = useNavigate();
  const mode = /\/register\/?$/.test(location.pathname) ? 'register' : 'login';

  const loginHeading = useRef(null);
  const registerHeading = useRef(null);
  const previousMode = useRef(mode);

  // After a switch, move focus to the visible form so keyboard users aren't left on a hidden button.
  useEffect(() => {
    if (previousMode.current === mode) return;
    previousMode.current = mode;
    (mode === 'login' ? loginHeading : registerHeading).current?.focus({ preventScroll: true });
  }, [mode]);

  // Carry router state (e.g. the page a guest was sent away from) across the switch.
  const switchTo = (next) => {
    if (next !== mode) navigate(PATHS[next], { state: location.state });
  };

  return (
    <AuthLayout>
      <div className="auth-card" data-mode={mode}>
        <section className="auth-panel auth-panel--login" inert={mode !== 'login'}>
          <div className="@container w-full">
            <LoginForm headingRef={loginHeading} onSwitch={() => switchTo('register')} />
          </div>
        </section>

        <section className="auth-panel auth-panel--register" inert={mode !== 'register'}>
          <div className="@container w-full">
            <RegisterForm headingRef={registerHeading} onSwitch={() => switchTo('login')} />
          </div>
        </section>

        {/* Sliding overlay (tablet and up). On phones each form shows its own switch link instead. */}
        <div className="auth-overlay-wrap">
          <div className="auth-overlay">
            <div className="auth-overlay-panel auth-overlay-panel--welcome" inert={mode !== 'register'}>
              <OverlayContent
                title="Welcome back"
                text="Already have an account? Log in to pick up where you left off."
                action="Log in"
                onAction={() => switchTo('login')}
              />
            </div>
            <div className="auth-overlay-panel auth-overlay-panel--join" inert={mode !== 'login'}>
              <OverlayContent
                title="Create an account"
                text="Discover meals around Oriental Mindoro that match your taste, budget, and location."
                action="Register"
                onAction={() => switchTo('register')}
              />
            </div>
          </div>
        </div>
      </div>
    </AuthLayout>
  );
}

function OverlayContent({ title, text, action, onAction }) {
  return (
    <>
      <p className="flex items-center gap-2 text-[13px] font-semibold text-lime">
        <SparkleIcon size={15} />
        Food that fits you
      </p>
      <h2 className="mt-4 text-[28px] leading-tight font-bold tracking-tight">{title}</h2>
      <p className="mt-3 max-w-[290px] text-[15px] leading-relaxed text-white/80">{text}</p>
      <Button variant="lime" size="lg" onClick={onAction} className="auth-overlay-button mt-8 min-w-[168px]">
        {action}
      </Button>
    </>
  );
}
