'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import Link from 'next/link';
import { Check, Loader2 } from 'lucide-react';
import { api } from '@/lib/axios';
import type { SitioSchemas } from '@/types/panel';
import { LoadError, ErrorAlert } from '@/app/components/common/Alert';
import SectionTitle from '@/app/components/common/SectionTitle';
import { apiError } from '@/features/appointments/appointments';
import { card, shortWhen, type LeadTask } from '../leads';
import { ghost } from './ui';

type TasksData = SitioSchemas['LeadTasksList'];
type Due = 'overdue' | 'today' | 'next';

const GROUPS: { due: Due; title: string; empty: string; tone: string }[] = [
  { due: 'overdue', title: 'Vencidas', empty: 'Ninguna tarea vencida.', tone: 'text-rose-700' },
  { due: 'today', title: 'Hoy', empty: 'Nada para hoy.', tone: 'text-brand-ink' },
  { due: 'next', title: 'Próximas', empty: 'No hay tareas más adelante.', tone: 'text-slate-600' },
];

export default function LeadTasksView({ params, onChanged }: { params: Record<string, unknown>; onChanged: () => void }) {
  const [groups, setGroups] = useState<Partial<Record<Due, TasksData>>>({});
  const [loadError, setLoadError] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState('');
  const seq = useRef(0);
  const key = JSON.stringify(params);

  const load = useCallback(() => {
    const id = ++seq.current;
    const filters = JSON.parse(key) as Record<string, unknown>;
    Promise.all(GROUPS.map(({ due }) => api.get<TasksData>('/admin/web/lead-tasks', { params: { ...filters, due } })))
      .then((all) => { if (id !== seq.current) return; setLoadError(''); setGroups(Object.fromEntries(GROUPS.map(({ due }, i) => [due, all[i].data]))); })
      .catch((err) => { if (id === seq.current) setLoadError(apiError(err, 'No se pudieron cargar las tareas.')); });
  }, [key]);

  useEffect(() => { load(); }, [load]);

  const more = async (due: Due) => {
    const current = groups[due];
    if (!current?.next_cursor) return;
    try {
      setBusy(due);
      const res = await api.get<TasksData>('/admin/web/lead-tasks', { params: { ...params, due, cursor: current.next_cursor } });
      setGroups((all) => ({ ...all, [due]: { ...res.data, items: [...current.items, ...res.data.items] } }));
    } catch (err) {
      setError(apiError(err, 'No se pudieron cargar más tareas.'));
    } finally { setBusy(''); }
  };

  const done = async (task: LeadTask) => {
    try {
      setBusy(task.id);
      setError('');
      await api.put(`/admin/web/lead-tasks/${task.id}`, { done: true });
      load();
      onChanged();
    } catch (err) {
      setError(apiError(err, 'No se pudo marcar la tarea.'));
    } finally { setBusy(''); }
  };

  if (loadError) return <LoadError message={loadError} onRetry={load} />;

  return (
    <div className="space-y-5" data-lead-tasks>
      <ErrorAlert message={error} />
      {GROUPS.map(({ due, title, empty, tone }) => {
        const group = groups[due];
        return (
          <section key={due} className={`${card} p-4 sm:p-5 space-y-3`} data-task-group={due}>
            <SectionTitle><span className={tone}>{title}{group ? ` (${group.counts[due]})` : ''}</span></SectionTitle>
            {!group ? <Loader2 className="animate-spin text-slate-500" size={18} /> : group.items.length === 0 ? <p className="text-sm text-slate-500">{empty}</p> : (
              <ul className="divide-y divide-slate-100">
                {group.items.map((task) => (
                  <li key={task.id} className="flex flex-wrap items-center gap-3 py-3" data-task={task.id}>
                    <span className="flex-1 min-w-[10rem] text-sm">
                      <span className="block font-bold text-brand-ink">{task.title}</span>
                      <Link href={`/admin/funnel/${task.lead_id}`} className="block text-brand-accent hover:text-brand-ink">{[task.lead_name, task.lead_business].filter(Boolean).join(', ')}</Link>
                      <span className={`block text-xs ${due === 'overdue' ? 'font-semibold text-rose-700' : 'text-slate-500'}`}>{shortWhen(task.due_at)} · {task.owner_name ?? 'Sin responsable'}</span>
                    </span>
                    <button type="button" data-task-done={task.id} aria-label={`Marcar hecha: ${task.title}, ${task.lead_name}`} disabled={busy === task.id} onClick={() => done(task)} className={ghost}><Check size={14} /> Hecha</button>
                  </li>
                ))}
              </ul>
            )}
            {group?.next_cursor && <button type="button" disabled={busy === due} onClick={() => more(due)} className="text-xs font-bold text-brand-accent hover:text-brand-ink cursor-pointer">Ver más</button>}
          </section>
        );
      })}
    </div>
  );
}
