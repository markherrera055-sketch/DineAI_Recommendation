import { useEffect, useState } from 'react';
import api from '../lib/api';

/**
 * Loads illustrative sample data for a UI-only screen from a role-protected API endpoint.
 */
export function useSampleData(path) {
  const [result, setResult] = useState({ path: null, data: null, error: null });

  useEffect(() => {
    let active = true;

    api
      .get(path)
      .then(({ data }) => active && setResult({ path, data, error: null }))
      .catch((error) => active && setResult({ path, data: null, error }));

    return () => {
      active = false;
    };
  }, [path]);

  const isLoading = result.path !== path;

  return {
    data: isLoading ? null : result.data,
    error: isLoading ? null : result.error,
    isLoading,
  };
}
