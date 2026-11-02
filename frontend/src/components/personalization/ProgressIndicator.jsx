export default function ProgressIndicator({ step, total, label }) {
  const percent = Math.round((step / total) * 100);

  return (
    <div className="w-full max-w-sm">
      <p className="text-[13px] font-semibold text-forest">
        Step {step} of {total} <span className="font-normal text-muted">— {label}</span>
      </p>
      <div
        role="progressbar"
        aria-label={`Step ${step} of ${total}: ${label}`}
        aria-valuemin={0}
        aria-valuemax={100}
        aria-valuenow={percent}
        className="mt-2 h-2 overflow-hidden rounded-full bg-mint"
      >
        <div className="h-full rounded-full bg-lime-deep transition-all" style={{ width: `${percent}%` }} />
      </div>
    </div>
  );
}
