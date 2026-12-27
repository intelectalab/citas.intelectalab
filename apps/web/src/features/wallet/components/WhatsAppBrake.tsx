'use client';

import { useCallback, useEffect, useState } from 'react';
import { Loader2, MessageCircle, Pencil, Plus } from 'lucide-react';
import SectionTitle from '@/app/components/common/SectionTitle';
import Select from '@/app/components/common/Select';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { PagedList } from '@/app/components/common/Pager';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import type { SaldoSchemas } from '@/types/panel';

type Brake = SaldoSchemas['WhatsAppBrake'];

const count = (value: number) => value.toLocaleString('es-PE');
const digits = (value: string) => value.replace(/\D/g, '').slice(0, 7);

export default function WhatsAppBrake() {
  const [data, setData] = useState<Brake | null>(null);
  const [limit, setLimit] = useState('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  const [editing, setEditing] = useState<{ id: string; name: string; limit: string; fixed: boolean } | null>(null);
  const [formError, setFormError] = useState('');

  const load = useCallback(() => api.get<Brake>('/admin/whatsapp-brake')
    .then((res) => { setData(res.data); setLimit(String(res.data.limit)); setError(''); })
    .catch((err) => setError(apiError(err, 'No se pudo cargar el freno de WhatsApp.'))), []);

  useEffect(() => { load(); }, [load]);

  const save = async (url: string, value: number | null, message: string, fail: (text: string) => void) => {
    try {
      setBusy(true);
      setNotice('');
      fail('');
      const res = await api.put<Brake>(url, { limit: value });
      setData(res.data);
      setLimit(String(res.data.limit));
      setEditing(null);
      setNotice(message);
    } catch (err) {
      fail(apiError(err, 'No se pudo guardar.'));
    } finally {
      setBusy(false);
    }
  };

  const saveOne = (value: number | null) => editing && save(`/admin/tenants/${editing.id}/whatsapp-brake`, value, value === null ? `Listo: ${editing.name} vuelve a usar el número de todos.` : `Listo: ${editing.name} puede enviar hasta ${count(value)} por día.`, setFormError);

  const start = (row?: Brake['exceptions'][number]) => {
    setFormError('');
    setEditing(row ? { id: row.id, name: row.name, limit: String(row.limit), fixed: true } : { id: '', name: '', limit: '', fixed: false });
  };

  return (
    <section className="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5 space-y-4" data-whatsapp-brake>
      <SectionTitle><MessageCircle size={16} className="text-brand-accent" /> Freno de emergencia de WhatsApp</SectionTitle>
      <p className="text-xs text-slate-500">Cada negocio le paga sus mensajes a Meta, así que ningún plan los limita. Este freno solo actúa si salen demasiados en un día: las promociones siguen al día siguiente, los avisos de citas salen por correo y se avisa al negocio y a ti.</p>
      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />
      {data && (
        <>
          <div className="flex flex-wrap items-end gap-3">
            <div className="w-full sm:w-64"><label className={labelClass} htmlFor="wb-limit">Mensajes por día para cada negocio</label><input id="wb-limit" inputMode="numeric" value={limit} onChange={(e) => setLimit(digits(e.target.value))} className={inputClass} /></div>
            <button type="button" data-brake-save disabled={busy || !(Number(limit) > 0)} onClick={() => save('/admin/whatsapp-brake', Number(limit), 'Listo: el freno quedó actualizado para todos los negocios.', setError)} className="inline-flex items-center gap-2 px-5 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">{busy && !editing && <Loader2 size={15} className="animate-spin" />} Guardar</button>
          </div>
          <div className="rounded-xl border border-slate-200">
            <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 border-b border-slate-100">
              <h3 className="text-sm font-bold text-brand-ink">Negocios con otro número</h3>
              <button type="button" data-brake-add onClick={() => start()} className="inline-flex items-center gap-1.5 text-xs font-bold text-brand-accent hover:text-brand-ink"><Plus size={14} /> Agregar negocio</button>
            </div>
            <PagedList items={data.exceptions} empty="Todos usan el mismo número." renderRow={(row) => (
              <li key={row.id} data-brake-tenant={row.id} className="flex items-center gap-3 px-4 py-2.5">
                <span className="flex-1 min-w-0"><span className="block text-sm font-semibold text-slate-800">{row.name}</span><span className="block text-xs text-slate-500">Hoy envió {count(row.used_today)}</span></span>
                <span className="text-sm font-bold text-slate-800 tabular-nums">{count(row.limit)} por día</span>
                <button type="button" onClick={() => start(row)} aria-label={`Cambiar el número de ${row.name}`} title="Cambiar" className="p-1.5 text-slate-500 hover:text-brand-accent hover:bg-brand-soft/20 rounded-lg"><Pencil size={16} /></button>
              </li>
            )} />
          </div>
        </>
      )}

      <FormDrawer isOpen={editing !== null} onClose={() => setEditing(null)} title={editing?.fixed ? editing.name : 'Otro número para un negocio'} subtitle="Freno de emergencia de WhatsApp" icon={<MessageCircle size={18} />}>
        {editing && data && (
          <div className="space-y-4" data-brake-form>
            {!editing.fixed && <Select label="Negocio" clearable={false} placeholder="Elige un negocio" value={editing.id} options={data.tenants.map((tenant) => ({ value: tenant.id, label: tenant.name }))} onChange={(e) => setEditing({ ...editing, id: String(e.target.value), name: data.tenants.find((tenant) => tenant.id === e.target.value)?.name ?? '' })} />}
            <div><label className={labelClass} htmlFor="wb-one">Mensajes por día</label><input id="wb-one" inputMode="numeric" value={editing.limit} onChange={(e) => setEditing({ ...editing, limit: digits(e.target.value) })} className={inputClass} /><p className="text-xs text-slate-500 mt-1">Los demás negocios siguen con {count(data.limit)}.</p></div>
            <ErrorAlert message={formError} />
            <button type="button" data-brake-one-save disabled={busy || !editing.id || !(Number(editing.limit) > 0)} onClick={() => saveOne(Number(editing.limit))} className="w-full flex items-center justify-center gap-2 px-5 py-3 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">{busy && <Loader2 size={15} className="animate-spin" />} Guardar</button>
            {editing.fixed && <button type="button" data-brake-reset disabled={busy} onClick={() => saveOne(null)} className="w-full px-5 py-2.5 text-sm font-bold text-slate-700 border border-slate-200 rounded-xl hover:bg-slate-50 disabled:opacity-50">Usar el mismo número que todos</button>}
          </div>
        )}
      </FormDrawer>
    </section>
  );
}
