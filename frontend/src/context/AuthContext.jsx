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
  useEffect(() => {
    const interceptor = api.interceptors.response.use(
      (response) => response,
      (error) => {
        if (error.response?.status === 401) setUser(null);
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

  const register = useCallback(async (details) => {
    await fetchCsrfCookie();
    const { data } = await api.post('/api/register', details);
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
    () => ({ user, isLoading, login, register, logout, updateUser }),
    [user, isLoading, login, register, logout, updateUser],
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

// eslint-disable-next-line react-refresh/only-export-components
export function useAuth() {
  const context = useContext(AuthContext);
  if (!context) throw new Error('useAuth must be used inside <AuthProvider>.');
  return context;
}
