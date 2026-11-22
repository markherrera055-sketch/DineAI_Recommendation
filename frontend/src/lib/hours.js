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
 * Editor state for every day. `set: false` means the day is left out ("Not provided");
 * `allDay` means open 24 hours.
 *
 * @param {Record<string, {closed: boolean, all_day?: boolean, open: string|null, close: string|null}>|null} hours
 */
export function toHoursForm(hours) {
  return Object.fromEntries(
    DAYS.map(({ key }) => {
      const day = hours?.[key];
      const closed = Boolean(day?.closed);
      return [
        key,
        { set: Boolean(day), closed, allDay: !closed && Boolean(day?.all_day), open: day?.open ?? '08:00', close: day?.close ?? '20:00' },
      ];
    }),
  );
}

/** Every day gets a copy of `source` (one day's editor state). */
export function applyToAllDays(form, source) {
  return Object.fromEntries(DAYS.map(({ key }) => [key, { ...form[key], ...source }]));
}

/** Every day ticked and open 24 hours. */
export function openAllDaysAllHours(form) {
  return applyToAllDays(form, { set: true, closed: false, allDay: true });
}

/** The API payload: only days the owner filled in; null when none. */
export function toHoursPayload(form) {
  const entries = DAYS.filter(({ key }) => form[key].set).map(({ key }) => {
    const day = form[key];
    if (day.closed) return [key, { closed: true }];
    if (day.allDay) return [key, { closed: false, all_day: true }];
    return [key, { closed: false, open: day.open, close: day.close }];
  });

  return entries.length ? Object.fromEntries(entries) : null;
}
