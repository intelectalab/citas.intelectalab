'use client';

import { useEffect, useSyncExternalStore } from 'react';
import { api } from '@/lib/axios';
import type { ConsolaInicioSchemas, InicioSchemas } from '@/types/panel';

export type MenuPending = InicioSchemas['HomeMenu'];
export type PlatformPending = ConsolaInicioSchemas['PlatformMenu'];

export const PENDING_EVENT = 'menu:refresh';

const EVERY = 60000;

export const refreshMenuPending = () => window.dispatchEvent(new Event(PENDING_EVENT));

function pendingStore<T>(url: string) {
  let state: T | null = null;
  const listeners = new Set<() => void>();

  const publish = (value: T | null) => {
    state = value;
    listeners.forEach((notify) => notify());
  };

  const subscribe = (notify: () => void) => {
    listeners.add(notify);
    return () => { listeners.delete(notify); };
  };

  const useValue = () => useSyncExternalStore(subscribe, () => state, () => null);

  const useLoader = (enabled: boolean, account: string | number | null) => {
    useEffect(() => {
      if (!enabled) return;
      let alive = true;
      const load = () => {
        if (document.visibilityState === 'hidden') return;
        api.get<T>(url).then((res) => { if (alive) publish(res.data); }).catch(() => undefined);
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
  };

  return { useValue, useLoader };
}

const business = pendingStore<MenuPending>('/home/menu');
const platform = pendingStore<PlatformPending>('/admin/menu');

export const useMenuPending = business.useValue;
export const useMenuPendingLoader = business.useLoader;
export const usePlatformPending = platform.useValue;
export const usePlatformPendingLoader = platform.useLoader;
