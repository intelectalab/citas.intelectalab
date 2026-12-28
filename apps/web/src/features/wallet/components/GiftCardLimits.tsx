'use client';

import { useEffect, useState } from 'react';
import { Gift, Loader2 } from 'lucide-react';
import SectionTitle from '@/app/components/common/SectionTitle';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import type { SaldoSchemas } from '@/types/panel';

type Limits = SaldoSchemas['GiftCardLimits'];

const FIELDS: { key: keyof Limits; label: string }[] = [
  { key: 'max_amount', label: 'Máximo por gift card (S/)' },
  { key: 'max_daily', label: 'Máximo por persona al día (S/)' },
  { key: 'hold_hours', label: 'Espera de la primera compra (horas)' },
];

export default function GiftCardLimits() {
  const [form, setForm] = useState<Record<keyof Limits, string> | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);

  const fill = (data: Limits) => setForm({ max_amount: String(data.max_amount), max_daily: String(data.max_daily), hold_hours: String(data.hold_hours) });

  useEffect(() => {
    api.get<Limits>('/admin/gift-card-limits').then((res) => fill(res.data)).catch((err) => setError(apiError(err, 'No se pudieron cargar los topes de gift cards.')));
  }, []);

  const save = async () => {
    if (!form) return;
    try {
      setBusy(true);
      setError('');
      setNotice('');
      const res = await api.put<Limits>('/admin/gift-card-limits', { max_amount: Number(form.max_amount), max_daily: Number(form.max_daily), hold_hours: Number(form.hold_hours || 0) });
      fill(res.data);
      setNotice('Listo: los topes ya valen para todos los negocios.');
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5 space-y-4" data-gift-card-limits>
      <SectionTitle><Gift size={16} className="text-brand-accent" /> Topes de las gift cards en línea</SectionTitle>
      <p className="text-xs text-slate-500">Cada negocio pone sus propios montos, pero nunca por encima de estos. Sirven para frenar compras con tarjetas robadas.</p>
      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />
      {form && (
        <>
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
            {FIELDS.map(({ key, label }) => <div key={key} className="flex flex-col justify-end"><label className={labelClass} htmlFor={`gl-${key}`}>{label}</label><input id={`gl-${key}`} inputMode="numeric" value={form[key]} onChange={(e) => setForm({ ...form, [key]: e.target.value.replace(/\D/g, '').slice(0, 6) })} className={inputClass} /></div>)}
          </div>
          <button type="button" data-gift-limits-save disabled={busy || !(Number(form.max_amount) > 0)} onClick={save} className="inline-flex items-center gap-2 px-5 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">{busy && <Loader2 size={15} className="animate-spin" />} Guardar</button>
        </>
      )}
    </section>
  );
}
