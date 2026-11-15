import { useCallback, useEffect, useState } from 'react';

/**
 * Loads one analytics dashboard section with an `analyticsApi` function.
 *
 * - A new request starts whenever `params` change by value; the previous one is aborted.
 * - While it runs, the previous `data` stays available so charts dim instead of
 *   flashing empty (check `isLoading`).
 * - `reload()` retries after an error.
 *
 * @param {(params: object, options: { signal: AbortSignal }) => Promise<any>} fetcher a stable (module-level) function
 * @param {object} params
 */
export function useAnalyticsSection(fetcher, params) {
  const paramsKey = JSON.stringify(params);
  const [reloadKey, setReloadKey] = useState(0);
  const requestKey = `${paramsKey}#${reloadKey}`;
  const [result, setResult] = useState({ key: null, data: null, error: null });

  useEffect(() => {
    const controller = new AbortController();

    fetcher(JSON.parse(paramsKey), { signal: controller.signal })
      .then((data) => setResult({ key: requestKey, data, error: null }))
      .catch((error) => {
        if (!controller.signal.aborted) setResult((current) => ({ key: requestKey, data: current.data, error }));
      });

    return () => controller.abort();
  }, [fetcher, paramsKey, requestKey]);

  const reload = useCallback(() => setReloadKey((key) => key + 1), []);
  const isLoading = result.key !== requestKey;

  return { data: result.data, error: isLoading ? null : result.error, isLoading, reload };
}
