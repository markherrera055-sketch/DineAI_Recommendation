import { DAYS } from '../../lib/hours';
import { cn } from '../../lib/cn';

const timeInput = 'h-10 w-[118px] rounded-lg border border-line bg-white px-2.5 text-sm focus:border-forest focus:outline-none disabled:bg-canvas disabled:text-muted';

/**
 * Weekly hours editor. `value` comes from toHoursForm(); errors are Laravel's
 * `opening_hours.mon.open`-style field errors.
 */
export default function OpeningHoursEditor({ value, onChange, errors = {} }) {
  const update = (day, changes) => onChange({ ...value, [day]: { ...value[day], ...changes } });

  return (
    <fieldset className="rounded-xl border border-line p-4">
      <legend className="px-1 text-sm font-semibold text-ink">Opening hours</legend>
      <p className="mb-3 text-[13px] text-muted">Tick the days you want to show. Customers see “Not provided” for unticked days. Times are Philippine time.</p>
      <ul className="space-y-2.5">
        {DAYS.map(({ key, label }) => {
          const day = value[key];
          const dayError = errors[`opening_hours.${key}.open`] ?? errors[`opening_hours.${key}.close`] ?? errors[`opening_hours.${key}`];
          return (
            <li key={key}>
              <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                <label className="flex w-[118px] items-center gap-2 text-sm font-medium">
                  <input type="checkbox" checked={day.set} onChange={(event) => update(key, { set: event.target.checked })} className="size-4 accent-forest" />
                  {label}
                </label>
                <label className={cn('flex items-center gap-2 text-[13px]', !day.set && 'opacity-50')}>
                  <input
                    type="checkbox"
                    checked={day.closed}
                    disabled={!day.set}
                    onChange={(event) => update(key, { closed: event.target.checked })}
                    className="size-4 accent-forest"
                  />
                  Closed
                </label>
                <input
                  type="time"
                  aria-label={`${label} opening time`}
                  value={day.open}
                  disabled={!day.set || day.closed}
                  onChange={(event) => update(key, { open: event.target.value })}
                  className={timeInput}
                />
                <span className="text-muted" aria-hidden="true">
                  –
                </span>
                <input
                  type="time"
                  aria-label={`${label} closing time`}
                  value={day.close}
                  disabled={!day.set || day.closed}
                  onChange={(event) => update(key, { close: event.target.value })}
                  className={timeInput}
                />
              </div>
              {dayError && <p className="mt-1 text-[13px] text-danger">{dayError}</p>}
            </li>
          );
        })}
      </ul>
      <p className="mt-3 text-[12px] text-muted">A closing time earlier than the opening time means you close after midnight.</p>
    </fieldset>
  );
}
