const dateFormat = new Intl.DateTimeFormat('en-PH', { month: 'short', day: 'numeric', year: 'numeric' });
const dateTimeFormat = new Intl.DateTimeFormat('en-PH', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' });

/** "Nov 2, 2026", or an em dash when there's no date. */
export function formatDate(iso) {
  return iso ? dateFormat.format(new Date(iso)) : '—';
}

/** "Nov 2, 2026, 3:15 PM". */
export function formatDateTime(iso) {
  return iso ? dateTimeFormat.format(new Date(iso)) : '—';
}

/** "Nov 7" from "2026-11-07" without timezone shifts. */
export function shortDay(date) {
  const [year, month, day] = date.split('-').map(Number);
  return new Date(year, month - 1, day).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' });
}
