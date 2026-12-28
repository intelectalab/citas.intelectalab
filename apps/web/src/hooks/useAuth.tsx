'use client';

import { createContext, useContext, useEffect, useState, ReactNode } from 'react';
import { api } from '@/lib/axios';
import { setCurrencies } from '@/lib/currency';
import { setFilterZone } from '@/app/components/ui/table/dateFilters';
import type { AccesosSchemas } from '@/types/panel';
import { linkThemeToAccount } from '@/hooks/useTheme';
import { clearAgendaCopy } from '@/features/device/agendaCopy';
import { leavePush } from '@/features/device/push';
import { DEMO_EXIT, authToken, demoToken, endDemo } from '@/lib/session';

export type User = AccesosSchemas['AuthUser'];

export type UserFeatures = User['features'];

export type TenantVocabulary = AccesosSchemas['TenantVocabulary'];

export type UserTenant = AccesosSchemas['AuthTenant'];

export type AppointmentStatus = AccesosSchemas['AppointmentStatusInfo'];

interface AuthContextType {
  user: User | null;
  loading: boolean;
  login: (token: string, userData: User | AccesosSchemas['SessionUser']) => void;
  logout: () => Promise<void>;
  refetchUser: () => Promise<void>;
  hasFeature: (featureKey: string) => boolean;
  hasModule: (moduleKey: string) => boolean;
  hasRole: (roleSlug: string) => boolean;
  can: (permission: string) => boolean;
  startImpersonation: (tenantId: string, payload: { reason: string; ticket_id?: string | null }) => Promise<void>;
  stopImpersonation: () => Promise<void>;
}

const PLATFORM_TOKEN_KEY = 'platform_auth_token';

const restorePlatformSession = (): boolean => {
  const platformToken = localStorage.getItem(PLATFORM_TOKEN_KEY);
  if (!platformToken) return false;

  localStorage.setItem('last_activity', String(Date.now()));
  clearAgendaCopy();
  localStorage.setItem('auth_token', platformToken);
  localStorage.removeItem(PLATFORM_TOKEN_KEY);
  localStorage.removeItem('user');
  window.location.href = '/admin/tenants';
  return true;
};

const AuthContext = createContext<AuthContextType>({
  user: null,
  loading: true,
  login: () => { },
  logout: async () => { },
  refetchUser: async () => { },
  hasFeature: () => false,
  hasModule: () => false,
  hasRole: () => false,
  can: () => false,
  startImpersonation: async () => { },
  stopImpersonation: async () => { },
});

export const AuthProvider = ({ children }: { children: ReactNode }) => {
  const [user, setStoredUser] = useState<User | null>(null);
  const setUser = (value: User | null) => {
    if (value) setCurrencies(value.currencies, value.tenant?.currency?.code);
    setFilterZone(value?.tenant?.timezone);
    setStoredUser(value);
  };
  const [loading, setLoading] = useState(true);

  const fetchUser = async () => {
    const tokenGuardado = authToken();
    const enDemo = Boolean(demoToken());

    if (!tokenGuardado) {
        setUser(null);
      localStorage.removeItem('user');
      setLoading(false);
      return;
    }

    try {
      const response = await api.get<User>('/user');
      const userData = response.data;

      setUser(userData);
      if (enDemo) return;
      localStorage.setItem('user', JSON.stringify(userData));
      linkThemeToAccount(userData.theme, userData.impersonator ? null : (theme) => { api.put('/account/theme', { theme }).catch(() => undefined); });
    } catch (error: any) {
      setUser(null);

      if (error.response?.status === 401 && !enDemo) {
        if (restorePlatformSession()) return;

        console.warn('[useAuth] Token inválido o expirado. Limpiando sesión...');
        clearAgendaCopy();
        localStorage.removeItem('auth_token');
        localStorage.removeItem('user');
        setUser(null);

        if (window.location.pathname !== '/login') {
          window.location.href = '/login';
        }
      }
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    const savedUser = demoToken() ? null : localStorage.getItem('user');
    if (savedUser) {
      try {
        setUser(JSON.parse(savedUser));
      } catch (e) {
        console.error('Error parseando usuario en localStorage:', e);
      }
    }

    fetchUser();
  }, []);

  const login = (token: string, userData: User | AccesosSchemas['SessionUser']) => {
    endDemo();
    clearAgendaCopy();
    localStorage.setItem('last_activity', String(Date.now()));
    localStorage.setItem('auth_token', token);
    localStorage.setItem('user', JSON.stringify(userData));
    setLoading(true);
    void fetchUser();
  };

  const logout = async () => {
    if (demoToken()) {
      await api.post('/logout').catch(() => undefined);
      endDemo();
      window.location.href = DEMO_EXIT;
      return;
    }
    const token = localStorage.getItem('auth_token');
    clearAgendaCopy();
    try {
      if (token) {
        const idle = (localStorage.getItem('logout_reason') ?? '').startsWith('idle');
        const endpoint = await leavePush();
        await api.post('/logout', { ...(idle ? { reason: 'idle' } : {}), ...(endpoint ? { push_endpoint: endpoint } : {}) });
      }
    } catch (error) {
      console.error('[useAuth] Error cerrando sesión en servidor:', error);
    } finally {
      localStorage.removeItem('auth_token');
      localStorage.removeItem(PLATFORM_TOKEN_KEY);
      localStorage.removeItem('user');
      localStorage.removeItem('last_activity');
      window.location.href = '/login';
    }
  };

  const startImpersonation = async (tenantId: string, payload: { reason: string; ticket_id?: string | null }) => {
    const platformToken = localStorage.getItem('auth_token');
    const res = await api.post(`/tenants/${tenantId}/impersonate`, payload);

    clearAgendaCopy();
    if (platformToken) localStorage.setItem(PLATFORM_TOKEN_KEY, platformToken);
    localStorage.setItem('last_activity', String(Date.now()));
    localStorage.setItem('auth_token', res.data.access_token);
    localStorage.removeItem('user');
    window.location.href = '/home';
  };

  const stopImpersonation = async () => {
    try {
      await api.post('/impersonation/stop', {});
    } catch (error) {
      console.error('[useAuth] Error cerrando la sesión de soporte:', error);
    }

    if (!restorePlatformSession()) {
      localStorage.removeItem('auth_token');
      localStorage.removeItem('user');
      window.location.href = '/login';
    }
  };

  const hasFeature = (featureKey: string): boolean => {
    if (user?.is_saas_admin) return true;
    return !!user?.features?.[featureKey];
  };

  const hasModule = (moduleKey: string): boolean => {
    if (user?.is_saas_admin) return true;
    return moduleKey.split('|').some((key) => user?.tenant?.modules?.includes(key) ?? false);
  };

  const hasRole = (roleSlug: string): boolean => {
    if (user?.is_saas_admin && roleSlug === 'saas_admin') return true;
    return user?.roles?.includes(roleSlug) ?? false;
  };

  const can = (permission: string): boolean => {
    if (user?.permissions) return permission.split('|').some((name) => user.permissions!.includes(name));
    return Boolean(user?.is_tenant_admin);
  };

  return (
    <AuthContext.Provider
      value={{
        user,
        loading,
        login,
        logout,
        refetchUser: fetchUser,
        hasFeature,
        hasModule,
        hasRole,
        can,
        startImpersonation,
        stopImpersonation
      }}
    >
      {children}
    </AuthContext.Provider>
  );
};

export const useAuth = () => useContext(AuthContext);