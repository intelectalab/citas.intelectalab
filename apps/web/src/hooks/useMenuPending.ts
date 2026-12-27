'use client';

import { useEffect, useSyncExternalStore } from 'react';
import { api } from '@/lib/axios';
import type { InicioSchemas } from '@/types/panel';

export type MenuPending = InicioSchemas['HomeMenu'];

export const PENDING_EVENT = 'menu:refresh';

const EVERY = 60000;
let state: MenuPending | null = null;
const listeners = new Set<() => void>();

const publish = (value: MenuPending | null) => {
  state = value;
  listeners.forEach((notify) => notify());
};

const subscribe = (notify: () => void) => {
  listeners.add(notify);
  return () => { listeners.delete(notify); };
};

export const refreshMenuPending = () => window.dispatchEvent(new Event(PENDING_EVENT));

export const useMenuPending = () => useSyncExternalStore(subscribe, () => state, () => null);

export function useMenuPendingLoader(enabled: boolean, account: string | number | null) {
  useEffect(() => {
    if (!enabled) return;
    let alive = true;
    const load = () => {
      if (document.visibilityState === 'hidden') return;
      api.get<MenuPending>('/home/menu').then((res) => { if (alive) publish(res.data); }).catch(() => undefined);
    };
    load();
    const timer = window.setInterval(load, EVERY);
    window.addEventListener(PENDING_EVENT, load);
    document.addEventListener('visibilitychange', load);
    return () => {
      alive = false;
      window.clearInterval(timer);
      window.removeEventListener(PENDING_EVENT, load);
      document.removeEventListener('visibilitychange', load);
      publish(null);
    };
  }, [enabled, account]);
}
