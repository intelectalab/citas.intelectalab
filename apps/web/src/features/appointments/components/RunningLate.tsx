'use client';

import { useEffect, useState } from 'react';
import { BellRing } from 'lucide-react';
import { api } from '@/lib/axios';
import Select from '@/app/components/common/Select';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { useVocabulary } from '@/hooks/useVocabulary';
import type { AgendaSchemas } from '@/types/panel';
import { apiError, timeOf } from '../appointments';

type Preview = AgendaSchemas['RunningLate'];

const CHOICES = [5, 10, 15, 20, 30, 45, 60, 90];

export default function RunningLate({ appointmentId, overdue, onDone }: { appointmentId: string; overdue: boolean; onDone: () => void }) {
  const vocab = useVocabulary();
  const [open, setOpen] = useState(false);
  const [minutes, setMinutes] = useState(15);
  const [move, setMove] = useState(true);
  const [preview, setPreview] = useState<Preview | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [done, setDone] = useState('');

  useEffect(() => {
    if (!open) return;
    let alive = true;
    api.get<Preview>(`/appointments/${appointmentId}/running-late`, { params: { minutes } })
      .then((res) => { if (alive) { setPreview(res.data); setError(''); } })
      .catch((err) => { if (alive) setError(apiError(err, 'No se pudo ver qué citas siguen.')); });
    return () => { alive = false; };
  }, [open, minutes, appointmentId]);

  const send = async () => {
    try {
      setBusy(true);
      setError('');
      const res = await api.post<Preview & { message: string }>(`/appointments/${appointmentId}/running-late`, { minutes, move });
      setDone(res.data.message);
      setPreview(res.data);
      setOpen(false);
      onDone();
    } catch (err) {
      setError(apiError(err, 'No se pudo avisar.'));
    } finally {
      setBusy(false);
    }
  };

  const affected = preview?.affected ?? [];
  const client = vocab.client.toLowerCase();

  return (
    <div className="mt-3 space-y-2" data-running-late>
      <SuccessAlert message={done} />
      {!open ? (
        <button
          type="button"
          data-running-late-open
          onClick={() => { setDone(''); setOpen(true); }}
          className={`flex items-center gap-2 px-3 py-1.5 text-sm font-semibold rounded-lg border transition-colors ${overdue ? 'bg-rose-600 border-rose-600 text-white hover:bg-rose-700' : 'bg-white border-slate-200 text-slate-700 hover:bg-slate-50'}`}
        >
          <BellRing size={15} /> {overdue ? 'Se está alargando: avisar al siguiente' : 'Se va a alargar: avisar al siguiente'}
        </button>
      ) : (
        <div className="p-3 bg-white border border-slate-200 rounded-xl space-y-3" data-running-late-form>
          <div className="flex flex-wrap items-center gap-2">
            <span className="text-sm text-slate-700">Le falta más o menos</span>
            <div className="w-36" data-running-late-minutes>
              <Select
                ariaLabel="Cuánto le falta"
                clearable={false}
                value={String(minutes)}
                onChange={(e) => setMinutes(Number(e.target.value))}
                options={CHOICES.map((value) => ({ value: String(value), label: `${value} min` }))}
              />
            </div>
          </div>

          {preview && (affected.length === 0 ? (
            <p className="text-sm text-slate-600" data-running-late-none>
              Terminaría cerca de las {timeOf(preview.expected_end)}. Con ese tiempo la siguiente cita no se retrasa.
            </p>
          ) : (
            <>
              <p className="text-sm text-slate-600">Terminaría cerca de las {timeOf(preview.expected_end)}. Estas citas se retrasan:</p>
              <ul className="divide-y divide-slate-100 border border-slate-100 rounded-lg" data-running-late-list>
                {affected.map((item) => (
                  <li key={item.id} className="px-3 py-2 text-sm flex flex-wrap items-center justify-between gap-2" data-running-late-item={item.code}>
                    <span className="text-slate-800 font-semibold">{timeOf(item.starts_at)} · {item.customer}</span>
                    <span className="text-slate-600">
                      pasaría a las <strong className="text-slate-900">{timeOf(item.new_starts_at)}</strong> (+{item.delay_minutes} min)
                      {item.here && <span className="ml-1.5 px-1.5 rounded bg-violet-50 text-violet-700 text-[11px] font-bold">Ya llegó</span>}
                    </span>
                  </li>
                ))}
              </ul>
              <label className="flex items-start gap-2.5 cursor-pointer">
                <input type="checkbox" checked={move} onChange={(e) => setMove(e.target.checked)} data-running-late-move className="mt-0.5 rounded border-slate-300 text-brand focus:ring-brand-soft" />
                <span className="text-sm text-slate-800">Correr sus citas a la nueva hora</span>
              </label>
              <p className="text-xs text-slate-500">
                Se avisa por mensaje a cada {client} que aún no llegó. {move ? 'Sus citas quedan con la nueva hora en la agenda.' : 'Sus citas se quedan con la hora de siempre.'}
              </p>
            </>
          ))}

          <ErrorAlert message={error} />

          <div className="flex items-center justify-end gap-2">
            <button type="button" onClick={() => setOpen(false)} className="px-3 py-1.5 text-sm font-semibold text-slate-600 rounded-lg hover:bg-slate-50">Cerrar</button>
            <button
              type="button"
              data-running-late-send
              disabled={busy || !preview || affected.length === 0}
              onClick={send}
              className="px-3 py-1.5 text-sm font-bold bg-brand text-white rounded-lg hover:bg-brand-hover disabled:opacity-50"
            >
              {busy ? 'Avisando...' : move ? 'Correr y avisar' : 'Solo avisar'}
            </button>
          </div>
        </div>
      )}
    </div>
  );
}
