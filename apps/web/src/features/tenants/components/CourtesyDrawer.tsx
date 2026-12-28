'use client';

import { useState } from 'react';
import { Gift, Loader2 } from 'lucide-react';
import { ErrorAlert } from '@/app/components/common/Alert';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError, formatDate } from '@/features/appointments/appointments';
import { api } from '@/lib/axios';
import type { EmpresasConsolaSchemas } from '@/types/panel';

export interface CourtesyTarget { key: string; name: string; until: string | null }

const untilText = (days: number) => {
  const date = new Date();
  date.setDate(date.getDate() + days);
  return date.toLocaleDateString('es-PE', { day: 'numeric', month: 'long', year: 'numeric' });
};

function Form({ tenant, module, days: max, onDone }: { tenant: { id: string; name: string }; module: CourtesyTarget; days: number; onDone: (text: string) => void }) {
  const [days, setDays] = useState(String(max));
  const [note, setNote] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const count = Number(days);
  const valid = Number.isInteger(count) && count >= 1 && count <= max;

  const send = async (call: () => Promise<unknown>, text: string) => {
    try {
      setBusy(true);
      setError('');
      await call();
      onDone(text);
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally {
      setBusy(false);
    }
  };

  if (module.until) {
    return (
      <div className="space-y-4" data-courtesy-end>
        <p className="text-sm text-slate-700">«{module.name}» se apaga solo el {formatDate(module.until.slice(0, 10), { day: 'numeric', month: 'long', year: 'numeric' })}. Si lo quitas ahora, {tenant.name} deja de usarlo en este momento. Lo que guardó no se borra.</p>
        <ErrorAlert message={error} />
        <button type="button" data-courtesy-remove disabled={busy} onClick={() => send(() => api.delete(`/admin/tenants/${tenant.id}/courtesy/${module.key}`), `Listo: «${module.name}» ya no está de cortesía.`)} className="w-full flex items-center justify-center gap-2 px-5 py-3 text-sm font-bold text-rose-700 border border-rose-200 rounded-xl hover:bg-rose-50 disabled:opacity-50">{busy && <Loader2 size={15} className="animate-spin" />} Quitar la cortesía</button>
      </div>
    );
  }

  return (
    <form className="space-y-4" data-courtesy-form onSubmit={(event) => { event.preventDefault(); if (valid && !busy) send(() => api.post<EmpresasConsolaSchemas['CourtesyGiven']>(`/admin/tenants/${tenant.id}/courtesy`, { module: module.key, days: count, note: note.trim() || null }), `Listo: ${tenant.name} puede usar «${module.name}» de cortesía.`); }}>
      <div>
        <label className={labelClass} htmlFor="courtesy-days">Cuántos días</label>
        <input id="courtesy-days" inputMode="numeric" value={days} onChange={(e) => setDays(e.target.value.replace(/\D/g, '').slice(0, 3))} className={inputClass} />
        <p className={`text-xs mt-1 ${valid ? 'text-slate-500' : 'text-rose-700'}`}>{valid ? `Lo podrá usar hasta el ${untilText(count)}.` : `Escribe un número de 1 a ${max}.`}</p>
      </div>
      <div>
        <label className={labelClass} htmlFor="courtesy-note">Motivo (opcional)</label>
        <input id="courtesy-note" maxLength={200} value={note} onChange={(e) => setNote(e.target.value)} className={inputClass} placeholder="Ej. Quiere probarlo antes de pagarlo" />
      </div>
      <ul className="text-sm text-slate-600 list-disc pl-5 space-y-1">
        <li>No se cobra ni se renueva: ese día se apaga solo.</li>
        <li>Le avisamos ahora y otra vez unos días antes de que termine.</li>
        <li>Queda anotado en la bitácora con tu nombre.</li>
      </ul>
      <ErrorAlert message={error} />
      <button type="submit" data-courtesy-give disabled={busy || !valid} className="w-full flex items-center justify-center gap-2 px-5 py-3 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">{busy && <Loader2 size={15} className="animate-spin" />} Dar {valid ? `${count} ${count === 1 ? 'día' : 'días'}` : 'días'} sin costo</button>
    </form>
  );
}

export default function CourtesyDrawer({ tenant, module, days, onClose, onDone }: { tenant: { id: string; name: string }; module: CourtesyTarget | null; days: number; onClose: () => void; onDone: (text: string) => void }) {
  return (
    <FormDrawer isOpen={module !== null} onClose={onClose} title={module?.until ? 'Módulo de cortesía' : 'Dar de cortesía'} subtitle={module ? `${module.name} · ${tenant.name}` : undefined} icon={<Gift size={18} />}>
      {module && <Form key={module.key} tenant={tenant} module={module} days={days} onDone={onDone} />}
    </FormDrawer>
  );
}
