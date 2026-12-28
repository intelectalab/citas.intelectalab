'use client';

import { useEffect } from 'react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import type { Appointment } from '@/features/appointments/appointments';
import type { PushState } from '@/features/microsite/types';
import { agendaRows, clearAgendaCopy, DEFAULT_IDLE_MINUTES, dropStaleCopy, localDay, readPref, saveAgendaCopy, WHOLE_DAY } from './agendaCopy';
import { isInstalled } from './push';

export const AGENDA_PREF_EVENT = 'agenda-sin-internet';
export const AGENDA_EVERY = 5 * 60_000;

export function useAgendaCopy(): void {
  const { user, can, hasModule } = useAuth();
  const id = user?.id ?? null;
  const allowed = Boolean(id && user?.tenant && !user.impersonator && !user.is_saas_admin && !user.is_saas_support && can('agenda.view') && hasModule('agenda'));
  const business = user?.tenant?.name ?? '';
  const minutes = user?.offline_hide === false ? WHOLE_DAY : user?.idle_minutes || DEFAULT_IDLE_MINUTES;

  useEffect(() => {
    if (!id) return;
    if (!allowed || !isInstalled()) {
      clearAgendaCopy();
      return;
    }

    let alive = true;
    let fallback: boolean | null = null;
    let running = false;

    const copy = async () => {
      dropStaleCopy(id);
      if (running) return;
      running = true;
      try {
        if (fallback === null) {
          const { offline } = (await api.get<PushState>('/push')).data;
          fallback = offline.allowed && offline.default;
          if (!offline.allowed) { clearAgendaCopy(); return; }
        }
        if (!(readPref(id) ?? fallback)) { clearAgendaCopy(); return; }
        const token = localStorage.getItem('auth_token');
        const day = localDay();
        const { data } = await api.get<Appointment[]>('/appointments', { params: { date: day } });
        if (!alive || !token || localStorage.getItem('auth_token') !== token || day !== localDay() || !(readPref(id) ?? fallback)) return;
        saveAgendaCopy({ owner: id, business, day, saved_at: Date.now(), idle_minutes: minutes, items: agendaRows(data, day) });
      } catch (error) {
        if ((error as { response?: { status?: number } }).response?.status === 403) clearAgendaCopy();
      } finally {
        running = false;
      }
    };

    const back = () => { if (document.visibilityState === 'visible') void copy(); };
    void copy();
    const timer = window.setInterval(copy, AGENDA_EVERY);
    const day = window.setInterval(() => dropStaleCopy(id), 60_000);
    document.addEventListener('visibilitychange', back);
    window.addEventListener('online', back);
    window.addEventListener(AGENDA_PREF_EVENT, back);
    return () => {
      alive = false;
      window.clearInterval(timer);
      window.clearInterval(day);
      document.removeEventListener('visibilitychange', back);
      window.removeEventListener('online', back);
      window.removeEventListener(AGENDA_PREF_EVENT, back);
    };
  }, [id, allowed, business, minutes]);
}
