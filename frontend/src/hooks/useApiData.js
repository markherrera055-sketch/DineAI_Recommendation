import { useCallback, useEffect, useState } from 'react';
import api from '../lib/api';

/**
 * GETs a Laravel endpoint with optional query params. Empty params are dropped.
 *
 * While a new request runs (new params or `reload()`), the previous `data` stays
 * available so tables don't flash empty; check `isLoading` to dim them.
 */
export function useApiData(path, params = {}) {
  const query = new URLSearchParams(Object.entries(params).filter(([, value]) => value !== '' && value != null)).toString();
  const url = query ? `${path}?${query}` : path;
  const [reloadKey, setReloadKey] = useState(0);
  const requestKey = `${url}#${reloadKey}`;
  const [result, setResult] = useState({ key: null, data: null, error: null });

  useEffect(() => {
    let active = true;

    api
      .get(url)
      .then(({ data }) => active && setResult({ key: requestKey, data, error: null }))
      .catch((error) => active && setResult((current) => ({ key: requestKey, data: current.data, error })));

    return () => {
      active = false;
    };
  }, [url, requestKey]);

  const reload = useCallback(() => setReloadKey((key) => key + 1), []);
  const isLoading = result.key !== requestKey;

  return { data: result.data, error: isLoading ? null : result.error, isLoading, reload };
}
