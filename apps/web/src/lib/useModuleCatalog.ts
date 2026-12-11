'use client';

import { useEffect, useSyncExternalStore } from 'react';
import { api } from '@/lib/axios';
import { ensureModuleCatalog, moduleCatalogVersion, subscribeModuleCatalog, type ModuleRow } from './modules';

export const loadModuleCatalog = () => ensureModuleCatalog(() => api.get<ModuleRow[]>('/modules').then((res) => res.data));

export function useModuleCatalog() {
  const version = useSyncExternalStore(subscribeModuleCatalog, moduleCatalogVersion, () => 0);
  useEffect(() => { loadModuleCatalog(); }, []);
  return version;
}
