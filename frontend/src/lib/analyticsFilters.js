/**
 * Dashboard filter state, kept in the URL (`?range=30d&interval=day&municipality=…`) so
 * filtered views can be bookmarked and survive a refresh. Dates are DineAI local days
 * (Asia/Manila), matching what Laravel validates.
 */

export const TIMEZONE = 'Asia/Manila';
export const MAX_DAILY_DAYS = 366;

export const RANGE_PRESETS = [
  { value: '7d', label: '7 days', short: '7D', interval: 'day' },
  { value: '30d', label: '30 days', short: '30D', interval: 'day' },
  { value: '90d', label: '90 days', short: '90D', interval: 'week' },
  { value: '12m', label: '12 months', short: '12M', interval: 'month' },
  { value: 'ytd', label: 'This year', short: 'YTD', interval: 'month' },
];

export const INTERVALS = [
  { value: 'day', label: 'Daily' },
  { value: 'week', label: 'Weekly' },
  { value: 'month', label: 'Monthly' },
  { value: 'year', label: 'Yearly' },
];

export const DEFAULT_RANGE = '30d';

/** Today in Oriental Mindoro as "YYYY-MM-DD". */
export function today() {
  return new Intl.DateTimeFormat('en-CA', { timeZone: TIMEZONE, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
}

export function addDays(iso, days) {
  const date = new Date(`${iso}T00:00:00Z`);
  date.setUTCDate(date.getUTCDate() + days);
  return date.toISOString().slice(0, 10);
}

/** Inclusive number of days between two "YYYY-MM-DD" dates. */
export function daysBetween(from, to) {
  return Math.round((new Date(`${to}T00:00:00Z`) - new Date(`${from}T00:00:00Z`)) / 86_400_000) + 1;
}

function presetDates(preset, end) {
  switch (preset) {
    case '7d':
      return { from: addDays(end, -6), to: end };
    case '90d':
      return { from: addDays(end, -89), to: end };
    case '12m':
      return { from: addDays(`${Number(end.slice(0, 4)) - 1}${end.slice(4)}`, 1), to: end };
    case 'ytd':
      return { from: `${end.slice(0, 4)}-01-01`, to: end };
    default:
      return { from: addDays(end, -29), to: end };
  }
}

const isDate = (value) => /^\d{4}-\d{2}-\d{2}$/.test(value ?? '');

/**
 * Reads the URL into the filters sent to Laravel.
 *
 * @returns {{ range: string, from: string, to: string, interval: string, municipality: string, category: string }}
 */
export function readFilters(searchParams) {
  const end = today();
  let range = searchParams.get('range') ?? DEFAULT_RANGE;
  let from;
  let to;

  if (range === 'custom' && isDate(searchParams.get('from')) && isDate(searchParams.get('to'))) {
    from = searchParams.get('from');
    to = searchParams.get('to') > end ? end : searchParams.get('to');
    if (from > to) from = to;
  } else {
    if (!RANGE_PRESETS.some((preset) => preset.value === range)) range = DEFAULT_RANGE;
    ({ from, to } = presetDates(range, end));
  }

  const presetInterval = RANGE_PRESETS.find((preset) => preset.value === range)?.interval ?? 'day';
  let interval = INTERVALS.some((option) => option.value === searchParams.get('interval')) ? searchParams.get('interval') : presetInterval;
  if (interval === 'day' && daysBetween(from, to) > MAX_DAILY_DAYS) interval = 'week';

  return {
    range,
    from,
    to,
    interval,
    municipality: searchParams.get('municipality') ?? '',
    category: searchParams.get('category') ?? '',
  };
}

/** The filters as API params (without the UI-only `range`). */
export function toApiParams({ from, to, interval, municipality, category }) {
  return { from, to, interval, municipality, category };
}
