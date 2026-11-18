/**
 * Shared chart styling and formatting for the analytics dashboard.
 *
 * Single-series charts use the DineAI forest green. Multi-series charts use SERIES in
 * this fixed order (assigned by series, never by rank). The order was checked with a
 * colour-vision-deficiency validator: every adjacent pair stays distinguishable under
 * protanopia and deuteranopia. Yellow and pink sit below 3:1 contrast on white, so every
 * multi-series chart also has a legend and a table view.
 */
export const BRAND = '#195f49';
export const BRAND_SOFT = '#cfe0d4';
export const SERIES = ['#0f7a55', '#2a78d6', '#eb6834', '#6250d6', '#eda100', '#e87ba4'];

/** De-emphasised bars when one item is highlighted by a filter. */
export const DIMMED = '#c9d6cc';

export const GRID = '#e6ece5';
export const AXIS_TEXT = '#6b7a72';

export const axisProps = {
  tick: { fill: AXIS_TEXT, fontSize: 12 },
  tickLine: false,
  axisLine: { stroke: GRID },
};

/** Keep motion short; the dashboard refetches often as filters change. */
export const ANIMATION = { isAnimationActive: true, animationDuration: 350 };

const integer = new Intl.NumberFormat('en-PH');
const compact = new Intl.NumberFormat('en-PH', { notation: 'compact', maximumFractionDigits: 1 });

export function formatNumber(value) {
  return value == null ? '—' : integer.format(value);
}

export function formatCompact(value) {
  return value == null ? '—' : compact.format(value);
}

export function formatPercent(value, digits = 1) {
  return value == null ? '—' : `${Number(value).toFixed(digits).replace(/\.0+$/, '')}%`;
}

/** Local `Date` from "YYYY-MM-DD", without timezone shifts. */
function toDate(iso) {
  const [year, month, day] = iso.split('-').map(Number);
  return new Date(year, month - 1, day);
}

const fmt = (options) => new Intl.DateTimeFormat('en-PH', options);
const dayMonth = fmt({ month: 'short', day: 'numeric' });
const dayMonthYear = fmt({ month: 'short', day: 'numeric', year: 'numeric' });
const monthYear = fmt({ month: 'short', year: 'numeric' });
const monthOnly = fmt({ month: 'short' });

/** "Oct 16 – Nov 14, 2026" for a date range. */
export function formatRange(from, to) {
  if (!from || !to) return '';
  if (from === to) return dayMonthYear.format(toDate(from));
  const sameYear = from.slice(0, 4) === to.slice(0, 4);
  return `${(sameYear ? dayMonth : dayMonthYear).format(toDate(from))} – ${dayMonthYear.format(toDate(to))}`;
}

/** Full label for a time bucket `{ start, end }`, used in tooltips and tables. */
export function bucketLabel(bucket, interval) {
  switch (interval) {
    case 'week':
      return bucket.start === bucket.end ? dayMonthYear.format(toDate(bucket.start)) : formatRange(bucket.start, bucket.end);
    case 'month':
      return monthYear.format(toDate(bucket.start));
    case 'year':
      return bucket.start.slice(0, 4);
    default:
      return dayMonthYear.format(toDate(bucket.start));
  }
}

/** Short axis tick for a time bucket. */
export function bucketTick(bucket, interval, spansYears = false) {
  const date = toDate(bucket.start);
  switch (interval) {
    case 'month':
      return spansYears ? monthYear.format(date) : monthOnly.format(date);
    case 'year':
      return bucket.start.slice(0, 4);
    default:
      return dayMonth.format(date);
  }
}

/** Adds `label` and `tick` to each bucket of a series for Recharts. */
export function withBucketLabels(series, interval) {
  const spansYears = series.length > 0 && series[0].start.slice(0, 4) !== series[series.length - 1].start.slice(0, 4);
  return series.map((bucket) => ({ ...bucket, label: bucketLabel(bucket, interval), tick: bucketTick(bucket, interval, spansYears) }));
}

export const INTERVAL_NOUN = { day: 'day', week: 'week', month: 'month', year: 'year' };
