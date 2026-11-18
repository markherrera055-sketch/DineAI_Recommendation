import { useCallback, useEffect, useRef, useState } from 'react';
import { cachedGet } from '../lib/requestCache';

/**
 * GETs a Laravel endpoint with optional query params. Empty params are dropped.
 *
 * While a new request runs (new params or `reload()`), the previous `data` stays
 * available so tables don't flash empty; check `isLoading` to dim them.
 *
 * Requests go through `cachedGet`, so components asking for the same URL at the same
 * time share one request; `reload()` always fetches fresh data.
 */
export function useApiData(path, params = {}) {
  const query = new URLSearchParams(Object.entries(params).filter(([, value]) => value !== '' && value != null)).toString();
  const url = query ? `${path}?${query}` : path;
  const [reloadKey, setReloadKey] = useState(0);
  const requestKey = `${url}#${reloadKey}`;
  const [result, setResult] = useState({ key: null, data: null, error: null });
  const forceNext = useRef(false);

  useEffect(() => {
    let active = true;
    const force = forceNext.current;
    forceNext.current = false;

    cachedGet(url, { force })
      .then((data) => active && setResult({ key: requestKey, data, error: null }))
      .catch((error) => active && setResult((current) => ({ key: requestKey, data: current.data, error })));

    return () => {
      active = false;
    };
  }, [url, requestKey]);

  const reload = useCallback(() => {
    forceNext.current = true;
    setReloadKey((key) => key + 1);
  }, []);
  const isLoading = result.key !== requestKey;

  return { data: result.data, error: isLoading ? null : result.error, isLoading, reload };
}
