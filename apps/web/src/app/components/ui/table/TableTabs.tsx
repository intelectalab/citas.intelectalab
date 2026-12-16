'use client';

import { useMemo, useRef, useState, useSyncExternalStore } from 'react';
import { motion } from 'framer-motion';
import { ChevronDown, Plus, X } from 'lucide-react';
import Floating from '@/app/components/common/Floating';
import styles from './DataTable.module.css';

export const VISIBLE_TABS = 4;

interface Tab {
  id: string;
  label: string;
  count?: number;
}

const PINNED_EVENT = 'table-tabs-pinned';

const parsePinned = (raw: string): string[] => {
  try {
    const value = JSON.parse(raw);
    return Array.isArray(value) ? value.filter((id) => typeof id === 'string') : [];
  } catch {
    return [];
  }
};

const subscribePinned = (onChange: () => void) => {
  window.addEventListener(PINNED_EVENT, onChange);
  window.addEventListener('storage', onChange);
  return () => {
    window.removeEventListener(PINNED_EVENT, onChange);
    window.removeEventListener('storage', onChange);
  };
};

const readRaw = (key: string) => {
  try {
    return localStorage.getItem(key) ?? '[]';
  } catch {
    return '[]';
  }
};

export default function TableTabs({ tabs, activeTab, onChoose, storageKey }: { tabs: Tab[]; activeTab: string; onChoose: (id: string) => void; storageKey: string }) {
  const [open, setOpen] = useState(false);
  const raw = useSyncExternalStore(subscribePinned, () => readRaw(storageKey), () => '[]');
  const pinned = useMemo(() => parsePinned(raw), [raw]);
  const moreRef = useRef<HTMLButtonElement>(null);

  const crowded = tabs.length > VISIBLE_TABS + 1;
  const fixed = crowded ? tabs.slice(0, VISIBLE_TABS) : tabs;
  const rest = crowded ? tabs.slice(VISIBLE_TABS) : [];
  const added = rest.filter((tab) => pinned.includes(tab.id) || tab.id === activeTab);
  const others = rest.filter((tab) => !added.includes(tab));

  const save = (next: string[]) => {
    try {
      localStorage.setItem(storageKey, JSON.stringify(next));
    } catch {}
    window.dispatchEvent(new Event(PINNED_EVENT));
  };

  const add = (id: string) => {
    if (!pinned.includes(id)) save([...pinned, id]);
    onChoose(id);
    setOpen(false);
  };

  const remove = (id: string) => {
    save(pinned.filter((value) => value !== id));
    if (activeTab === id && tabs[0]) onChoose(tabs[0].id);
  };

  const tabButton = (tab: Tab, removable: boolean) => {
    const isActive = activeTab === tab.id;
    return (
      <span key={tab.id} className="relative flex items-center shrink-0">
        <button type="button" onClick={() => onChoose(tab.id)} className={styles.tabBtn} style={removable ? { paddingRight: '1.75rem' } : undefined}>
          {isActive && (
            <motion.div layoutId="activeTabBackground" className={styles.activeIndicator} transition={{ type: 'spring', stiffness: 400, damping: 30 }} />
          )}
          <span className={isActive ? styles.tabTextActive : styles.tabText}>{tab.label}</span>
          {tab.count !== undefined && <span className={`${styles.tabCount} ${isActive ? styles.tabCountActive : ''}`}>{tab.count}</span>}
        </button>
        {removable && (
          <button
            type="button"
            data-tab-remove={tab.id}
            aria-label={`Quitar la pestaña ${tab.label}`}
            title="Quitar de la barra"
            onClick={() => remove(tab.id)}
            className="absolute right-1.5 z-10 p-0.5 rounded-md text-slate-500 hover:text-slate-800 hover:bg-slate-200 transition-colors"
          >
            <X size={13} aria-hidden="true" />
          </button>
        )}
      </span>
    );
  };

  return (
    <div className={styles.tabsContainer}>
      <div className={styles.tabsList}>
        {fixed.map((tab) => tabButton(tab, false))}
        {added.map((tab) => tabButton(tab, true))}
        {others.length > 0 && (
          <button
            ref={moreRef}
            type="button"
            data-tabs-more
            aria-haspopup="menu"
            aria-expanded={open}
            onClick={() => setOpen((value) => !value)}
            className={styles.tabBtn}
          >
            <span className={styles.tabText}>Más</span>
            <ChevronDown size={14} className={`text-slate-500 transition-transform ${open ? 'rotate-180' : ''}`} aria-hidden="true" />
          </button>
        )}
      </div>
      <Floating
        anchorRef={moreRef}
        open={open}
        onClose={() => setOpen(false)}
        role="menu"
        ariaLabel="Agregar una pestaña"
        className="min-w-[230px] bg-white border border-slate-200 rounded-xl shadow-xl py-1.5"
      >
        <p className="px-3.5 pt-1 pb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-500">Agregar a la barra</p>
        {others.map((tab) => (
          <button
            key={tab.id}
            type="button"
            role="menuitem"
            onClick={() => add(tab.id)}
            className="w-full flex items-center justify-between gap-3 px-3.5 py-2 text-sm text-slate-700 hover:bg-slate-50 text-left"
          >
            <span className="flex items-center gap-2">
              <Plus size={14} className="text-slate-500" aria-hidden="true" />
              {tab.label}
            </span>
            {tab.count !== undefined && <span className="text-xs font-semibold text-slate-500 bg-slate-100 rounded-full px-2 py-0.5">{tab.count}</span>}
          </button>
        ))}
      </Floating>
    </div>
  );
}
