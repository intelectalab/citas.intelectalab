'use client';

import { useEffect, useState } from 'react';

export type Theme = 'light' | 'dark';

const STORAGE_KEY = 'theme';
const EVENT = 'app-theme-change';

const readTheme = (): Theme => {
  if (typeof window === 'undefined') return 'light';
  return localStorage.getItem(STORAGE_KEY) === 'dark' ? 'dark' : 'light';
};

const applyTheme = (theme: Theme) => {
  document.documentElement.dataset.theme = theme;
};

let saveToAccount: ((theme: Theme) => void) | null = null;

export const linkThemeToAccount = (accountTheme: string | null | undefined, save: ((theme: Theme) => void) | null) => {
  saveToAccount = save;
  if (typeof window === 'undefined' || !save) return;
  if (accountTheme === 'light' || accountTheme === 'dark') {
    if (readTheme() !== accountTheme) {
      localStorage.setItem(STORAGE_KEY, accountTheme);
      window.dispatchEvent(new Event(EVENT));
    }
  } else if (localStorage.getItem(STORAGE_KEY)) {
    save(readTheme());
  }
};

export function useTheme() {
  const [theme, setThemeState] = useState<Theme>('light');

  useEffect(() => {
    const sync = () => {
      const current = readTheme();
      setThemeState(current);
      applyTheme(current);
    };

    sync();
    window.addEventListener(EVENT, sync);
    window.addEventListener('storage', sync);
    return () => {
      window.removeEventListener(EVENT, sync);
      window.removeEventListener('storage', sync);
    };
  }, []);

  const setTheme = (next: Theme) => {
    localStorage.setItem(STORAGE_KEY, next);
    window.dispatchEvent(new Event(EVENT));
    saveToAccount?.(next);
  };

  return { theme, setTheme, toggleTheme: () => setTheme(theme === 'dark' ? 'light' : 'dark') };
}
