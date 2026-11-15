/**
 * Pieces shared by LoginForm and RegisterForm so both sides of the sliding card use the
 * same typography and spacing.
 */

/** Form title. AuthPage moves focus here after a switch (the button that was used slides away). */
export function AuthFormHeader({ title, subtitle }) {
  return (
    <header>
      <h1 data-auth-heading tabIndex={-1} className="text-[26px] leading-tight font-bold tracking-tight text-ink focus:outline-none">
        {title}
      </h1>
      <p className="mt-1.5 text-[15px] text-muted">{subtitle}</p>
    </header>
  );
}

/**
 * "New to DineAI? Create an account" under the form. Only on narrow screens: wider screens
 * switch with the sliding side panel instead.
 */
export function AuthSwitchPrompt({ prompt, action, onSwitch, children }) {
  return (
    <div className="auth-switch-prompt mt-6 text-center text-sm text-muted">
      <p>
        {prompt}{' '}
        <button type="button" onClick={onSwitch} className="font-semibold text-forest hover:underline">
          {action}
        </button>
      </p>
      {children && <p className="mx-auto mt-2 max-w-xs text-xs leading-relaxed">{children}</p>}
    </div>
  );
}
