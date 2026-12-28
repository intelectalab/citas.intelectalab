import axios from 'axios';
import { clearAgendaCopy } from '@/features/device/agendaCopy';
import { reportFieldErrors } from './formErrorFocus';
import { DEMO_EXIT, authToken, demoToken, endDemo } from './session';

export const api = axios.create({
  baseURL: process.env.NEXT_PUBLIC_API_URL || 'http://localhost:8000/api',
  withCredentials: true,
  headers: {
    'Content-Type': 'application/json',
    'Accept': 'application/json',
  },
});

export const BRANCH_FOCUS_KEY = 'branch_focus';

export function readBranchFocus(): string {
  if (typeof window === 'undefined') return '';
  try {
    return (demoToken() ? sessionStorage.getItem('demo_branch_focus') : localStorage.getItem(BRANCH_FOCUS_KEY)) ?? '';
  } catch {
    return '';
  }
}

export function saveBranchFocus(branchId: string): void {
  try {
    const [store, key] = demoToken() ? [sessionStorage, 'demo_branch_focus'] : [localStorage, BRANCH_FOCUS_KEY];
    if (branchId) store.setItem(key, branchId);
    else store.removeItem(key);
  } catch {}
}

const NO_IDEMPOTENCY =/^\/?(login|logout|password|webhooks)(\/|$)/;

export function newIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  return 'k' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12) + Math.random().toString(36).slice(2, 12);
}

api.interceptors.request.use((config) => {
  if (typeof window !== 'undefined') {
    const token = authToken();
    if (token) {
      config.headers.Authorization = `Bearer ${token}`;
    }
    const focus = readBranchFocus();
    if (focus && !config.headers['X-Branch-Id']) {
      config.headers['X-Branch-Id'] = focus;
    }
  }
  if ((config.method ?? 'get').toLowerCase() === 'post' && !NO_IDEMPOTENCY.test(config.url ?? '') && !config.headers['Idempotency-Key']) {
    config.headers['Idempotency-Key'] = newIdempotencyKey();
  }
  return config;
}, (error) => {
  return Promise.reject(error);
});

api.interceptors.response.use((response) => response, (error) => {
  if (axios.isAxiosError(error) && error.response?.status === 422 && error.response.data?.errors && typeof window !== 'undefined') {
    reportFieldErrors(Object.keys(error.response.data.errors));
  }
  if (axios.isAxiosError(error) && error.response?.data?.debug) {
    const debug = error.response.data.debug as { message?: string; file?: string; line?: number };
    const where = debug.file ? ` (${debug.file}:${debug.line ?? ''})` : '';
    console.warn(`Detalle del error del servidor [${error.response.status} ${error.config?.method?.toUpperCase() ?? ''} ${error.config?.url ?? ''}]: ${debug.message ?? JSON.stringify(debug)}${where}`);
  }
  if (axios.isAxiosError(error) && error.response?.status === 403 && error.response.data?.code === 'OUT_OF_SCOPE' && (error.config?.method ?? 'get').toLowerCase() === 'get' && typeof window !== 'undefined') {
    const page = window.location.pathname.split('/').filter(Boolean).pop() ?? '';
    if (/^[0-9a-f-]{36}$/i.test(page) && (error.config?.url ?? '').includes(page)) {
      window.dispatchEvent(new CustomEvent('screen-out-of-scope', { detail: { path: window.location.pathname, message: error.response.data?.message } }));
    }
  }
  if (axios.isAxiosError(error) && [402, 423].includes(error.response?.status ?? 0) && ['PLAN_LOCKED', 'TENANT_SUSPENDED', 'TENANT_RESTORING'].includes(error.response?.data?.code) && typeof window !== 'undefined') {
    window.dispatchEvent(new CustomEvent('plan-locked', { detail: error.response?.data?.message }));
  }
  if (axios.isAxiosError(error) && error.response?.status === 401 && demoToken()) {
    endDemo();
    window.location.assign(DEMO_EXIT);
    return Promise.reject(error);
  }
  if (axios.isAxiosError(error) && error.response?.status === 401 && error.response.data?.code === 'SESSION_EXPIRED' && typeof window !== 'undefined' && !localStorage.getItem('platform_auth_token')) {
    const { reason, minutes } = error.response.data;
    clearAgendaCopy();
    localStorage.setItem('logout_reason', reason === 'idle' && minutes ? `idle:${minutes}` : 'expired');
    localStorage.removeItem('auth_token');
    localStorage.removeItem('user');
    localStorage.removeItem('last_activity');
    if (window.location.pathname !== '/login') {
      window.location.href = '/login';
    }
  }
  if (axios.isAxiosError(error) && !error.response && !axios.isCancel(error)) {
    error.message = error.code === 'ECONNABORTED'
      ? 'El servidor tardó demasiado en responder. Inténtalo de nuevo en unos segundos.'
      : 'No hay conexión con el sistema. Revisa tu internet e inténtalo de nuevo.';
  }
  return Promise.reject(error);
});