import api from './api';

/**
 * Axios calls for the administrator's analytics dashboard (Laravel
 * `Admin\AnalyticsController`). Every section accepts the same filters:
 * `{ from, to, interval, municipality, category }`. Each function returns the
 * response body, `{ data, filters }` (the ranking also has `meta`).
 *
 * Pass `{ signal }` from an AbortController so superseded requests are cancelled
 * when filters change quickly.
 *
 * Sections requested in the same tick with the same filters (the dashboard opening, or a
 * filter changing) are combined into one `GET /api/admin/analytics/batch` request; each
 * caller still gets its own section, error and cancellation. The ranking table has its
 * own sorting and paging, so it is always requested on its own.
 */

/** Drops empty filters so they're not sent as `?municipality=`. */
function clean(params) {
  return Object.fromEntries(Object.entries(params).filter(([, value]) => value !== '' && value != null));
}

function abortError() {
  return new DOMException('The request was cancelled.', 'AbortError');
}

/** Shaped like an Axios error so `describeApiError()` shows the server's message. */
function sectionError(message) {
  return Object.assign(new Error(message), { response: { status: 500, data: { message } } });
}

let pending = new Map();
let flushScheduled = false;

function flush() {
  flushScheduled = false;
  const groups = [...pending.values()];
  pending = new Map();

  groups.forEach(({ filters, callers }) => {
    const live = callers.filter((caller) => !caller.signal?.aborted);
    callers.filter((caller) => caller.signal?.aborted).forEach((caller) => caller.reject(abortError()));
    if (live.length === 0) return;

    // Cancel the shared request only once every caller has given up on it.
    const controller = new AbortController();
    let waiting = live.length;
    live.forEach((caller) =>
      caller.signal?.addEventListener(
        'abort',
        () => {
          caller.reject(abortError());
          waiting -= 1;
          if (waiting === 0) controller.abort();
        },
        { once: true },
      ),
    );

    const sections = [...new Set(live.map((caller) => caller.section))];

    api
      .get('/api/admin/analytics/batch', { params: { ...filters, sections: sections.join(',') }, signal: controller.signal })
      .then(({ data: body }) =>
        live.forEach((caller) => {
          const failure = body.errors?.[caller.section];
          if (failure) caller.reject(sectionError(failure));
          else caller.resolve({ data: body.data[caller.section], filters: body.filters });
        }),
      )
      .catch((error) => live.forEach((caller) => caller.reject(error)));
  });
}

function batchedSection(section) {
  return (filters, { signal } = {}) =>
    new Promise((resolve, reject) => {
      if (signal?.aborted) {
        reject(abortError());
        return;
      }

      const cleaned = clean(filters);
      const key = JSON.stringify(cleaned);
      const group = pending.get(key) ?? { filters: cleaned, callers: [] };
      group.callers.push({ section, resolve, reject, signal });
      pending.set(key, group);

      if (!flushScheduled) {
        flushScheduled = true;
        setTimeout(flush, 0);
      }
    });
}

/**
 * Sent one tick later so a request cancelled straight away (React StrictMode's double
 * mount in development) never reaches the server; Axios would otherwise send it at once.
 */
function section(path) {
  return (filters, { signal } = {}) =>
    new Promise((resolve) => setTimeout(resolve, 0)).then(() => {
      if (signal?.aborted) throw abortError();
      return api.get(`/api/admin/analytics/${path}`, { params: clean(filters), signal }).then((response) => response.data);
    });
}

export const analyticsApi = {
  summary: batchedSection('summary'),
  registrations: batchedSection('registrations'),
  restaurants: batchedSection('restaurants'),
  foodPreferences: batchedSection('food-preferences'),
  recommendations: batchedSection('recommendations'),
  engagement: batchedSection('engagement'),
  budgets: batchedSection('budgets'),
  ratings: batchedSection('ratings'),
  /** Filters plus `{ sort, direction, page, per_page }`. */
  topRestaurants: section('top-restaurants'),
};
