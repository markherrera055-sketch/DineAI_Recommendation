import { createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react';
import api, { fetchCsrfCookie } from '../lib/api';

const AuthContext = createContext(null);

export function AuthProvider({ children }) {
  const [user, setUser] = useState(null);
  const [isLoading, setIsLoading] = useState(true);

  // Restore an existing session on first load.
  useEffect(() => {
    let active = true;

    api
      .get('/api/user')
      .then(({ data }) => active && setUser(data.data))
      .catch(() => active && setUser(null))
      .finally(() => active && setIsLoading(false));

    return () => {
      active = false;
    };
  }, []);

  // If the session expires while the app is open, drop the user so guards redirect to /login.
  // If Laravel reports the account is no longer approved (e.g. just suspended), record the
  // new status so guards send the user to their status page.
  useEffect(() => {
    const interceptor = api.interceptors.response.use(
      (response) => response,
      (error) => {
        const { status, data } = error.response ?? {};
        if (status === 401) setUser(null);
        if (status === 403 && data?.account_status) {
          setUser((current) => (current ? { ...current, status: data.account_status } : current));
        }
        return Promise.reject(error);
      },
    );

    return () => api.interceptors.response.eject(interceptor);
  }, []);

  const login = useCallback(async (credentials) => {
    await fetchCsrfCookie();
    const { data } = await api.post('/api/login', credentials);
    setUser(data.data);
    return data.data;
  }, []);

  /**
   * Public sign-up only creates customers; Laravel assigns the role and status. Restaurant
   * owner accounts are created by the System Admin under Admin → Restaurant Owners.
   */
  const register = useCallback(async (details) => {
    await fetchCsrfCookie();
    const { data } = await api.post('/api/register/customer', details);
    setUser(data.data);
    return data;
  }, []);

  /** Re-read the signed-in user, e.g. to see whether an application has been approved. */
  const refreshUser = useCallback(async () => {
    const { data } = await api.get('/api/user');
    setUser(data.data);
    return data.data;
  }, []);

  const logout = useCallback(async () => {
    try {
      await api.post('/api/logout');
    } finally {
      setUser(null);
    }
  }, []);

  // Merge server-confirmed changes (e.g. preference completion) into the signed-in user.
  const updateUser = useCallback((changes) => {
    setUser((current) => (current ? { ...current, ...changes } : current));
  }, []);

  const value = useMemo(
    () => ({ user, isLoading, login, register, logout, updateUser, refreshUser }),
    [user, isLoading, login, register, logout, updateUser, refreshUser],
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

// eslint-disable-next-line react-refresh/only-export-components
export function useAuth() {
  const context = useContext(AuthContext);
  if (!context) throw new Error('useAuth must be used inside <AuthProvider>.');
  return context;
}
