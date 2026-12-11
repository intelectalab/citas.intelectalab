export interface ModuleRow {
  key: string;
  name: string;
  is_core: boolean;
  sort_order?: number;
  group_key?: string | null;
  group_title?: string | null;
  group_sort?: number;
  hint?: string | null;
  off_effect?: string | null;
}

export interface ModuleGroup {
  key: string;
  title: string;
  items: { key: string; label: string; hint: string }[];
}

export const MODULE_GROUPS: ModuleGroup[] = [];

export const CORE_MODULE_LABELS: Record<string, string> = {};

export const OPTIONAL_MODULE_KEYS: string[] = [];

export const PENDING_SECTIONS: Record<string, { label: string; module: string }> = {};

export const MODULE_LABELS: Record<string, string> = {};

export const MODULE_HINTS: Record<string, string> = {};

export const MODULE_OFF_EFFECTS: Record<string, string> = {};

const CACHE_KEY = 'module-catalog';
let version = 0;
let loading: Promise<void> | null = null;
let loadedAt = 0;
const listeners = new Set<() => void>();

const refill = <T>(target: Record<string, T>, entries: [string, T][]) => {
  Object.keys(target).forEach((key) => delete target[key]);
  entries.forEach(([key, value]) => { target[key] = value; });
};

export function applyModuleCatalog(rows: ModuleRow[]) {
  const sorted = [...rows].sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0));
  const optional = sorted.filter((row) => !row.is_core);
  const groups = new Map<string, ModuleGroup & { sort: number }>();
  optional.forEach((row) => {
    const key = row.group_key || 'other';
    const group = groups.get(key) ?? { key, title: row.group_title || 'Otros', items: [], sort: row.group_sort ?? 99 };
    group.items.push({ key: row.key, label: row.name, hint: row.hint ?? '' });
    groups.set(key, group);
  });

  MODULE_GROUPS.splice(0, MODULE_GROUPS.length, ...[...groups.values()].sort((a, b) => a.sort - b.sort).map(({ key, title, items }) => ({ key, title, items })));
  OPTIONAL_MODULE_KEYS.splice(0, OPTIONAL_MODULE_KEYS.length, ...MODULE_GROUPS.flatMap((group) => group.items.map((item) => item.key)));
  refill(CORE_MODULE_LABELS, sorted.filter((row) => row.is_core).map((row) => [row.key, row.name]));
  refill(MODULE_LABELS, sorted.map((row) => [row.key, row.name]));
  refill(MODULE_HINTS, optional.filter((row) => row.hint).map((row) => [row.key, row.hint as string]));
  refill(MODULE_OFF_EFFECTS, optional.filter((row) => row.off_effect).map((row) => [row.key, row.off_effect as string]));
  version += 1;
  listeners.forEach((listener) => listener());
}

export const moduleCatalogVersion = () => version;

export const moduleCatalogReady = () => version > 0;

export function subscribeModuleCatalog(listener: () => void) {
  listeners.add(listener);
  return () => { listeners.delete(listener); };
}

export function ensureModuleCatalog(fetcher: () => Promise<ModuleRow[] | null | undefined>): Promise<void> {
  if (version === 0 && typeof window !== 'undefined') {
    try {
      const cached = JSON.parse(sessionStorage.getItem(CACHE_KEY) ?? 'null');
      if (Array.isArray(cached) && cached.length) applyModuleCatalog(cached);
    } catch {
    }
  }
  if (loading && (typeof window !== 'undefined' || Date.now() - loadedAt < 60000)) return loading;
  loadedAt = Date.now();
  loading = fetcher()
    .then((rows) => {
      if (!Array.isArray(rows) || rows.length === 0) return;
      applyModuleCatalog(rows);
      if (typeof window !== 'undefined') {
        try { sessionStorage.setItem(CACHE_KEY, JSON.stringify(rows)); } catch {}
      }
    })
    .catch(() => {
      loading = null;
    });
  return loading;
}
