'use client';

import { useState } from 'react';
import { Check, ListTodo, Loader2, RotateCcw } from 'lucide-react';
import { ErrorAlert } from '@/app/components/common/Alert';
import { PagedList } from '@/app/components/common/Pager';
import SectionTitle from '@/app/components/common/SectionTitle';
import { apiError } from '@/features/appointments/appointments';
import { useLoad } from '@/hooks/useLoad';
import { api } from '@/lib/axios';
import type { AutomatizacionesSchemas } from '@/types/panel';

type Task = AutomatizacionesSchemas['TeamTask'];

const day = (iso: string) => new Date(iso).toLocaleDateString('es-PE', { day: 'numeric', month: 'short' });

export default function CustomerTasks({ customerId }: { customerId: string }) {
  const [busy, setBusy] = useState('');
  const { data, error, setError, reload } = useLoad<Task[]>(
    () => api.get<AutomatizacionesSchemas['TeamTasks']>('/tasks', { params: { customer_id: customerId } }).then((res) => res.data.items),
    [customerId],
    (err) => apiError(err, 'No se pudieron cargar las tareas.'),
  );

  if (!error && !data?.length) return null;

  const mark = async (task: Task) => {
    try {
      setBusy(task.id);
      setError('');
      await api.put(`/tasks/${task.id}`, { done: !task.done_at });
      reload();
    } catch (err) {
      setError(apiError(err, 'No se pudo cambiar la tarea.'));
    } finally {
      setBusy('');
    }
  };

  return (
    <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs" data-card="tasks">
      <div className="space-y-2 px-6 pb-3 pt-5">
        <SectionTitle><ListTodo className="h-4 w-4 text-brand-accent" /> Tareas del equipo</SectionTitle>
        <ErrorAlert message={error} />
      </div>
      <PagedList
        items={data ?? []}
        empty="Sin tareas."
        renderRow={(task) => (
          <li key={task.id} className="flex items-center gap-3 px-6 py-3" data-task={task.id}>
            <div className="min-w-0 flex-1">
              <p className={`break-words text-sm font-semibold ${task.done_at ? 'text-slate-500 line-through' : 'text-slate-800'}`}>{task.title}</p>
              <p className="text-xs text-slate-600">
                {task.assigned_to?.name ?? 'Sin responsable'}
                {task.done_at ? ` · hecha el ${day(task.done_at)}${task.done_by ? ` por ${task.done_by}` : ''}` : task.due_at && <span className={task.overdue ? 'font-semibold text-rose-700' : ''}> · {task.overdue ? 'venció el' : 'para el'} {day(task.due_at)}</span>}
                {task.automation && ` · de «${task.automation}»`}
              </p>
            </div>
            {task.can_edit && (
              <button type="button" disabled={busy !== ''} data-task-done={task.id} aria-label={`${task.done_at ? 'Volver a abrir' : 'Marcar como hecha'}: ${task.title}`} onClick={() => mark(task)} className="inline-flex shrink-0 items-center gap-1.5 rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-slate-700 transition-colors hover:bg-slate-50 disabled:opacity-50">
                {busy === task.id ? <Loader2 size={14} className="animate-spin" /> : task.done_at ? <RotateCcw size={14} /> : <Check size={14} />} {task.done_at ? 'Volver a abrir' : 'Hecha'}
              </button>
            )}
          </li>
        )}
      />
    </section>
  );
}
