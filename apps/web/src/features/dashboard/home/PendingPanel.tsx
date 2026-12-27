'use client';

import { useState } from 'react';
import Link from 'next/link';
import { Check, ChevronDown, CircleAlert, CircleCheck, ListTodo, Loader2 } from 'lucide-react';
import { api } from '@/lib/axios';
import { useVocabulary } from '@/hooks/useVocabulary';
import { ErrorAlert } from '@/app/components/common/Alert';
import { apiError, dateOf, timeOf } from '@/features/appointments/appointments';
import { pendingTexts, TONES } from './pending';
import { linkClass, outlineClass, Panel, solidClass, type HomeData } from './shared';

const boxClass = 'w-9 h-9 rounded-lg flex items-center justify-center shrink-0';

export default function PendingPanel({ data, onOpen, onChanged }: { data: HomeData; onOpen: (id: string) => void; onChanged: () => void }) {
  const texts = pendingTexts(useVocabulary());
  const [open, setOpen] = useState(true);
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState('');
  const own = data.scope === 'own';

  const act = async (id: string, send: () => Promise<unknown>, fallback: string) => {
    setBusy(id);
    setError('');
    try {
      await send();
      onChanged();
    } catch (err) {
      setError(apiError(err, fallback));
    } finally {
      setBusy(null);
    }
  };

  return (
    <Panel title="Por resolver" card="pending">
      {error && <div className="mb-3"><ErrorAlert message={error} /></div>}

      {data.pending.length === 0 && data.tasks.length === 0 && (
        <p className="flex items-center gap-2.5 text-sm text-slate-600" data-pending-empty>
          <CircleCheck className="w-5 h-5 text-emerald-600 shrink-0" /> Todo al día: no hay nada por resolver.
        </p>
      )}

      <ul className="divide-y divide-slate-100 -my-3">
        {data.pending.map((item) => {
          const text = texts[item.key];
          const Icon = text?.icon ?? CircleAlert;
          const expands = item.key === 'to_confirm' && data.to_confirm.length > 0;
          const label = text ? (item.count === 1 ? text.one : text.many) : item.key;
          return (
            <li key={item.key} className="py-3" data-pending={item.key} data-count={item.count}>
              <div className="flex items-center gap-3">
                <span className={`${boxClass} ${TONES[text?.tone ?? 'info']}`}><Icon className="w-[18px] h-[18px]" aria-hidden="true" /></span>
                <div className="flex-1 min-w-0">
                  <p className="text-sm text-slate-700 leading-snug">
                    {!text?.state && <strong className="text-lg font-bold text-brand-ink">{item.count}</strong>} {text?.state ? <strong className="font-semibold text-brand-ink">{label}</strong> : label}
                  </p>
                  <p className="text-xs text-slate-500">{item.names?.length ? `${item.names.join(', ')}${item.count > item.names.length ? '…' : ''}` : text?.detail}</p>
                </div>
                {expands ? (
                  <button type="button" aria-expanded={open} aria-label={open ? 'Ocultar las citas por confirmar' : 'Mostrar las citas por confirmar'} onClick={() => setOpen(!open)} className="p-2 rounded-lg text-slate-600 hover:bg-slate-50 cursor-pointer">
                    <ChevronDown className={`w-4 h-4 transition-transform ${open ? 'rotate-180' : ''}`} />
                  </button>
                ) : (
                  <Link href={item.href} className={linkClass} aria-label={`Ver: ${item.count} ${label}`}>Ver</Link>
                )}
              </div>

              {expands && open && (
                <div className="mt-3 rounded-2xl bg-slate-50 px-3 divide-y divide-slate-200/70">
                  {data.to_confirm.map((visit) => (
                    <div key={visit.id} className="flex items-center gap-3 py-2.5" data-to-confirm={visit.id}>
                      <button type="button" onClick={() => onOpen(visit.id)} className="flex-1 min-w-0 text-left cursor-pointer">
                        <span className="block text-sm font-semibold text-brand-ink truncate">{visit.who}</span>
                        <span className="block text-xs text-slate-600 line-clamp-2">{dateOf(visit.starts_at) === dateOf(data.now) ? 'Hoy' : 'Mañana'} {timeOf(visit.starts_at)}{visit.service ? `, ${visit.service}` : ''}</span>
                      </button>
                      {data.can_confirm && (
                        <button
                          type="button"
                          data-confirm={visit.id}
                          disabled={busy !== null}
                          aria-label={`Confirmar la cita de ${visit.who}`}
                          onClick={() => act(visit.id, () => api.post(`/appointments/${visit.id}/status`, { status: 'confirmed' }), 'No se pudo confirmar la cita.')}
                          className={solidClass}
                        >
                          {busy === visit.id && <Loader2 className="w-3.5 h-3.5 animate-spin" />} Confirmar
                        </button>
                      )}
                    </div>
                  ))}
                  <Link href={item.href} className={`${linkClass} block py-2.5`}>{item.count > data.to_confirm.length ? `Ver las ${item.count} en la agenda` : 'Ver en la agenda'}</Link>
                </div>
              )}
            </li>
          );
        })}

        {data.tasks.length > 0 && (
          <li className="py-3" data-tasks>
            <div className="flex items-center gap-3 mb-2">
              <span className={`${boxClass} ${TONES.calm}`}><ListTodo className="w-[18px] h-[18px]" aria-hidden="true" /></span>
              <p className="text-sm font-semibold text-brand-ink">{own ? 'Tus tareas' : 'Tareas del equipo'}</p>
            </div>
            <ul className="rounded-2xl bg-slate-50 px-3 divide-y divide-slate-200/70">
              {data.tasks.map((task) => (
                <li key={task.id} className="flex items-center gap-3 py-2.5" data-task={task.id}>
                  <div className="flex-1 min-w-0">
                    <p className="text-sm font-semibold text-brand-ink break-words">{task.title}</p>
                    <p className="text-xs text-slate-600">
                      {task.customer && <Link href={`/customers/${task.customer.id}`} className="font-semibold text-brand-accent hover:text-brand-ink">{task.customer.name}</Link>}
                      {task.customer && ' · '}{task.assigned_to?.name ?? 'Sin responsable'}
                      {task.due_at && <span className={task.overdue ? 'text-rose-700 font-semibold' : ''}> · {task.overdue ? 'venció el' : 'para el'} {new Date(task.due_at).toLocaleDateString('es-PE', { day: 'numeric', month: 'short' })}</span>}
                    </p>
                  </div>
                  {task.can_edit && (
                    <button
                      type="button"
                      data-task-done={task.id}
                      disabled={busy !== null}
                      aria-label={`Marcar como hecha: ${task.title}`}
                      onClick={() => act(task.id, () => api.put(`/tasks/${task.id}`, { done: true }), 'No se pudo marcar la tarea como hecha.')}
                      className={outlineClass}
                    >
                      {busy === task.id ? <Loader2 className="w-3.5 h-3.5 animate-spin" /> : <Check className="w-3.5 h-3.5" />} Hecha
                    </button>
                  )}
                </li>
              ))}
            </ul>
          </li>
        )}
      </ul>
    </Panel>
  );
}
