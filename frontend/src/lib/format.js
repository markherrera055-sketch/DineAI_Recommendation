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
