import { useId } from 'react';
import Button from '../ui/Button';
import { LockIcon } from '../ui/Icons';

const pad = (value) => String(value).padStart(2, '0');

/** "02:00" from seconds. */
function formatCountdown(totalSeconds) {
  return `${pad(Math.floor(totalSeconds / 60))}:${pad(totalSeconds % 60)}`;
}

function spokenDuration(totalSeconds) {
  const minutes = Math.floor(totalSeconds / 60);
  const seconds = totalSeconds % 60;
  const parts = [];
  if (minutes) parts.push(`${minutes} minute${minutes === 1 ? '' : 's'}`);
  if (seconds || !minutes) parts.push(`${seconds} second${seconds === 1 ? '' : 's'}`);
  return parts.join(' ');
}

/**
 * Shown on the login page instead of the password field while the typed email is locked.
 * The time comes from Laravel's lockout response, so it is display only: the server
 * refuses sign-ins for this email until the lockout ends, whatever the page shows.
 */
export default function LockoutCard({ email, remainingMs, totalMs, endsAt, onUseDifferentEmail }) {
  const titleId = useId();
  const seconds = Math.max(0, Math.ceil(remainingMs / 1000));
  const progress = totalMs > 0 ? Math.min(100, Math.max(0, (remainingMs / totalMs) * 100)) : 0;
  const countdown = formatCountdown(seconds);
  const unlocksAt = new Date(endsAt).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' });

  return (
    <section aria-labelledby={titleId} className="lockout-card relative overflow-hidden rounded-2xl border border-tangerine/40 bg-[#fff8f1] px-5 pt-5 pb-4">
      <span aria-hidden="true" className="pointer-events-none absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-tangerine via-[#e0612a] to-tangerine" />

      <div className="flex items-center gap-3.5">
        <div className="relative flex size-12 shrink-0 items-center justify-center" aria-hidden="true">
          <span className="lockout-halo absolute inset-0 rounded-full bg-tangerine/30" />
          <span className="relative flex size-12 items-center justify-center rounded-full bg-gradient-to-br from-tangerine to-[#d9531e] text-white shadow-lg shadow-tangerine/30">
            <LockIcon size={22} strokeWidth={2.2} className="lockout-padlock" />
          </span>
        </div>
        <div role="alert" className="min-w-0">
          <p className="text-[11px] font-bold tracking-[0.16em] text-[#b45309] uppercase">Security lock</p>
          <h2 id={titleId} className="text-[18px] leading-tight font-bold tracking-tight text-ink">
            Account Temporarily Locked
          </h2>
          <p className="sr-only">
            Too many incorrect password attempts. Your account has been temporarily locked for security purposes. Email: {email}
          </p>
        </div>
      </div>
      <p aria-hidden="true" className="mt-2.5 text-[13px] leading-relaxed text-muted">
        Too many incorrect password attempts. Your account has been temporarily locked for security purposes.
      </p>

      <div className="mt-3.5 flex items-end justify-between gap-3">
        <div aria-hidden="true">
          <p className="text-[44px] leading-none font-bold tracking-tight text-[#8a3f0f] tabular-nums">{countdown}</p>
          <p className="mt-1 text-[11px] font-semibold tracking-wide text-[#8a3f0f]/70 uppercase">Time remaining</p>
        </div>
        <div className="pb-0.5 text-right text-xs font-semibold text-[#8a3f0f]/80">
          <p className="tabular-nums">{Math.ceil(progress)}% remaining</p>
          <p className="mt-0.5">Unlocks at {unlocksAt}</p>
        </div>
      </div>

      <div
        role="progressbar"
        aria-label="Lockout time remaining"
        aria-valuemin={0}
        aria-valuemax={100}
        aria-valuenow={Math.round(progress)}
        aria-valuetext={`${spokenDuration(seconds)} remaining`}
        className="mt-2.5 h-2.5 overflow-hidden rounded-full bg-[#f6dcc5]"
      >
        <div
          className="relative h-full rounded-full bg-gradient-to-r from-[#d9531e] to-tangerine transition-[width] duration-200 ease-linear"
          style={{ width: `${progress}%` }}
        >
          <span className="lockout-sheen absolute inset-0 rounded-full" />
        </div>
      </div>

      <p className="mt-3 text-[13px] text-ink">Please wait until the countdown reaches zero before trying again.</p>

      <Button type="button" size="lg" block disabled className="mt-3 tabular-nums">
        Log in available in {countdown}
      </Button>
      <p className="mt-2 text-center">
        <button type="button" onClick={onUseDifferentEmail} className="text-[13px] font-semibold text-forest hover:underline">
          Use a different email
        </button>
      </p>
    </section>
  );
}
