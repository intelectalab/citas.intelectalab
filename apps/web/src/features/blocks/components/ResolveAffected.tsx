'use client';

import { useState } from 'react';
import { CalendarClock, XCircle } from 'lucide-react';
import { api } from '@/lib/axios';
import Can from '@/app/components/common/Can';
import Select from '@/app/components/common/Select';
import DateField from '@/app/components/common/DateField';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError, formatDateTime } from '@/features/appointments/appointments';
import { useVocabulary } from '@/hooks/useVocabulary';
import type { AgendaSchemas } from '@/types/panel';

export type ResolveOutcome = { ok: boolean; text: string; failed: { code: string | null; message: string }[]; moved: { code: string; to: string }[] };

interface ResolveAffectedProps {
  ids: string[];
  defaultDate: string;
  onDone: () => void;
  onResult: (result: ResolveOutcome | null) => void;
}

export function ResolveResult({ result }: { result: ResolveOutcome | null }) {
  if (!result) return null;

  return (
    <div data-bulk-result className={`text-sm rounded-lg px-3 py-2 border space-y-1 ${result.ok ? 'text-emerald-700 bg-emerald-50 border-emerald-100' : 'text-amber-800 bg-amber-50 border-amber-200'}`}>
      <p>{result.text}</p>
      {result.moved.length > 0 && (
        <ul className="text-xs list-disc pl-4">
          {result.moved.map((m) => <li key={m.code}>{m.code}: ahora el {formatDateTime(m.to)}</li>)}
        </ul>
      )}
      {result.failed.length > 0 && (
        <ul className="text-xs list-disc pl-4">
          {result.failed.map((f, i) => <li key={i}>{f.code ? `${f.code}: ` : ''}{f.message}</li>)}
        </ul>
      )}
    </div>
  );
}

export default function ResolveAffected({ ids, defaultDate, onDone, onResult }: ResolveAffectedProps) {
  const vocab = useVocabulary();
  const pro = vocab.pick('pro', 'su mismo', 'su misma') + ' ' + vocab.pro.toLowerCase();
  const client = vocab.pick('client', 'Al', 'A la') + ' ' + vocab.client.toLowerCase();
  const [action, setAction] = useState<'' | 'move' | 'cancel'>('');
  const [mode, setMode] = useState<'first_free' | 'same_time'>('first_free');
  const [date, setDate] = useState(defaultDate);
  const [reason, setReason] = useState('');
  const [confirming, setConfirming] = useState(false);
  const [busy, setBusy] = useState(false);
  const count = ids.length;
  const plural = count === 1 ? 'la cita' : `las ${count} citas`;

  const open = (next: 'move' | 'cancel') => {
    setAction((current) => (current === next ? '' : next));
    setConfirming(false);
    onResult(null);
  };

  const move = async () => {
    try {
      setBusy(true);
      const res = await api.post<AgendaSchemas['BulkRescheduleResult']>('/appointments/bulk-reschedule', { ids, mode, date, reason: reason.trim() || null });
      onResult({ ok: res.data.failed.length === 0, text: res.data.message, failed: res.data.failed, moved: res.data.moved });
      setAction('');
      onDone();
    } catch (err) {
      onResult({ ok: false, text: apiError(err, 'No se pudieron reprogramar las citas.'), failed: [], moved: [] });
    } finally {
      setBusy(false);
    }
  };

  const cancel = async () => {
    if (!confirming) { setConfirming(true); return; }
    try {
      setBusy(true);
      const res = await api.post<AgendaSchemas['BulkStatusResult']>('/appointments/bulk-status', { ids, status: 'cancelled', reason: reason.trim() || null });
      const failed = res.data.failed ?? [];
      const text = `${res.data.done === 1 ? 'Se canceló 1 cita.' : `Se cancelaron ${res.data.done} citas.`}${failed.length ? ` ${failed.length} no se pudieron cancelar.` : ''}`;
      onResult({ ok: failed.length === 0, text, failed: failed.map((f) => ({ code: null, message: f.message })), moved: [] });
      setAction('');
      setConfirming(false);
      onDone();
    } catch (err) {
      onResult({ ok: false, text: apiError(err, 'No se pudieron cancelar las citas.'), failed: [], moved: [] });
    } finally {
      setBusy(false);
    }
  };

  const button = 'inline-flex items-center gap-1.5 px-3.5 py-2 text-sm font-medium bg-white border rounded-lg transition-colors disabled:opacity-50';

  return (
    <div className="space-y-3" data-resolve-affected>
      <div className="flex flex-wrap items-center gap-3">
        <Can permission="agenda.edit" what="reprogramar citas">
          <button type="button" data-bulk-move onClick={() => open('move')} className={`${button} ${action === 'move' ? 'border-brand-accent text-brand-ink' : 'border-slate-200 text-slate-700 hover:bg-slate-50'}`}>
            <CalendarClock size={15} /> Reprogramar todas
          </button>
        </Can>
        <Can permission="agenda.cancel" what="cancelar citas">
          <button type="button" data-bulk-cancel onClick={() => open('cancel')} className={`${button} ${action === 'cancel' ? 'border-red-300 text-red-700' : 'border-slate-200 text-slate-700 hover:bg-slate-50'}`}>
            <XCircle size={15} /> Cancelar todas
          </button>
        </Can>
      </div>

      {action === 'move' && (
        <div className="border border-slate-200 rounded-xl p-4 space-y-3" data-bulk-move-panel>
          <Select
            label="¿A qué horario se mueven?"
            value={mode}
            onChange={(e) => setMode(e.target.value === 'same_time' ? 'same_time' : 'first_free')}
            options={[
              { value: 'first_free', label: 'Al horario libre más cercano a su hora, desde ese día' },
              { value: 'same_time', label: 'A la misma hora, en ese día' },
            ]}
          />
          <div>
            <span className={labelClass}>Día</span>
            <DateField value={date} onChange={setDate} required />
          </div>
          <div>
            <label className={labelClass} htmlFor="bulk-move-reason">Motivo (opcional)</label>
            <input id="bulk-move-reason" className={inputClass} maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Ej. el doctor estará de viaje" />
          </div>
          <p className="text-xs text-slate-500">
            {mode === 'first_free'
              ? `Cada cita se mueve con ${pro} al horario libre más cercano a su hora, buscando hasta 14 días desde ese día. ${client} le llega el aviso de cambio como en una reprogramación normal.`
              : 'Cada cita se mueve a la misma hora en ese día. Si ese horario no está libre, esa cita se queda como estaba y te lo indicamos.'}
          </p>
          <button type="button" data-bulk-move-confirm disabled={busy || !date} onClick={move} className="px-4 py-2 text-sm font-semibold rounded-lg bg-brand text-white hover:bg-brand-ink transition-colors disabled:opacity-50">
            {busy ? 'Reprogramando...' : `Reprogramar ${plural}`}
          </button>
        </div>
      )}

      {action === 'cancel' && (
        <div className="border border-red-200 bg-red-50/40 rounded-xl p-4 space-y-3" data-bulk-cancel-panel>
          <div>
            <label className={labelClass} htmlFor="bulk-cancel-reason">Motivo de la cancelación</label>
            <input id="bulk-cancel-reason" className={inputClass} maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Ej. la sede estará cerrada" />
          </div>
          <p className="text-xs text-slate-600">Se cancelan {plural} con este motivo. {client} le llega el aviso de cancelación como en una cancelación normal.</p>
          <button type="button" data-bulk-cancel-confirm disabled={busy} onClick={cancel} className="px-4 py-2 text-sm font-semibold rounded-lg bg-red-600 text-white hover:bg-red-700 transition-colors disabled:opacity-50">
            {busy ? 'Cancelando...' : confirming ? `Sí, cancelar ${plural}` : `Cancelar ${plural}`}
          </button>
        </div>
      )}
    </div>
  );
}
