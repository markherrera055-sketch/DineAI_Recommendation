/** Mirrors App\Support\OpeningHours: day keys in display order. */
export const DAYS = [
  { key: 'mon', label: 'Monday' },
  { key: 'tue', label: 'Tuesday' },
  { key: 'wed', label: 'Wednesday' },
  { key: 'thu', label: 'Thursday' },
  { key: 'fri', label: 'Friday' },
  { key: 'sat', label: 'Saturday' },
  { key: 'sun', label: 'Sunday' },
];

/**
 * Editor state for every day. `set: false` means the day is left out ("Not provided").
 *
 * @param {Record<string, {closed: boolean, open: string|null, close: string|null}>|null} hours
 */
export function toHoursForm(hours) {
  return Object.fromEntries(
    DAYS.map(({ key }) => {
      const day = hours?.[key];
      return [key, { set: Boolean(day), closed: Boolean(day?.closed), open: day?.open ?? '08:00', close: day?.close ?? '20:00' }];
    }),
  );
}

/** The API payload: only days the owner filled in; null when none. */
export function toHoursPayload(form) {
  const entries = DAYS.filter(({ key }) => form[key].set).map(({ key }) => {
    const day = form[key];
    return [key, day.closed ? { closed: true } : { closed: false, open: day.open, close: day.close }];
  });

  return entries.length ? Object.fromEntries(entries) : null;
}
