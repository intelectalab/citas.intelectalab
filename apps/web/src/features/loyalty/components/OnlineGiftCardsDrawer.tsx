'use client';

import { useEffect, useState } from 'react';
import { Globe } from 'lucide-react';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { cleanAmount, money } from '@/features/sales/sales';
import type { FidelizacionSchemas } from '@/types/panel';

type Online = FidelizacionSchemas['OnlineGiftCards'];

interface Form { enabled: boolean; amounts: string[]; free: boolean; min: string; max: string; daily: string; refund: string; branch: string }

const toForm = ({ config }: Online): Form => ({
  enabled: config.enabled,
  amounts: [0, 1, 2].map((i) => (config.amounts[i] === undefined ? '' : String(config.amounts[i]))),
  free: config.free, min: String(config.min), max: String(config.max), daily: String(config.daily), refund: String(config.refund_days), branch: config.branch_id ?? '',
});

export default function OnlineGiftCardsDrawer({ isOpen, onClose, canEdit, onSaved }: { isOpen: boolean; onClose: () => void; canEdit: boolean; onSaved: (notice: string) => void }) {
  const [data, setData] = useState<Online | null>(null);
  const [form, setForm] = useState<Form | null>(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!isOpen) return;
    let active = true;
    setError('');
    api.get<Online>('/loyalty/online-gift-cards')
      .then((res) => { if (active) { setData(res.data); setForm(toForm(res.data)); } })
      .catch((err) => { if (active) setError(apiError(err, 'No se pudo cargar la venta en línea.')); });
    return () => { active = false; };
  }, [isOpen]);

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!form) return;
    try {
      setSaving(true);
      setError('');
      const res = await api.put<Online>('/loyalty/online-gift-cards', {
        enabled: form.enabled, amounts: form.amounts.filter(Boolean).map(Number), free: form.free, min: Number(form.min || 0), max: Number(form.max || 0),
        daily: Number(form.daily || 0), refund_days: Number(form.refund || 0), branch_id: form.branch || null,
      });
      onSaved(res.data.config.enabled ? 'Listo: tus clientes ya pueden regalar gift cards desde su portal y tu página.' : 'Guardado. La venta en línea está apagada.');
      onClose();
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally {
      setSaving(false);
    }
  };

  const number = (id: string, label: string, key: 'min' | 'max' | 'daily', help?: string) => form && (
    <div>
      <label className={labelClass} htmlFor={id}>{label}</label>
      <input id={id} inputMode="decimal" required disabled={!canEdit} value={form[key]} onChange={(e) => setForm({ ...form, [key]: cleanAmount(e.target.value) })} className={inputClass} />
      {help && <p className="text-xs text-slate-500 mt-1">{help}</p>}
    </div>
  );

  const blocked = Boolean(data?.blocker) && !form?.enabled;

  return (
    <FormDrawer isOpen={isOpen} onClose={onClose} title="Vender gift cards en línea" subtitle="Tus clientes las compran y se entregan por correo" icon={<Globe size={20} />}>
      {!form || !data ? (error ? <ErrorAlert message={error} /> : <p className="text-sm text-slate-500">Cargando…</p>) : (
        <form onSubmit={save} className="space-y-5" data-online-gift-form>
          <div className="flex items-center justify-between gap-4 rounded-xl border border-slate-200 px-4 py-3">
            <span><span className="block text-sm font-bold text-slate-800">Venta en línea</span><span className="block text-xs text-slate-500">El dinero llega a tu cuenta, igual que los demás pagos en línea.</span></span>
            <Switch checked={form.enabled} disabled={!canEdit || blocked} onChange={(enabled) => setForm({ ...form, enabled })} label="Vender gift cards en línea" />
          </div>
          {data.blocker && <p className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3" data-online-gift-blocker>{data.blocker}</p>}
          <fieldset className="space-y-2">
            <legend className={labelClass}>Montos para elegir (hasta tres)</legend>
            <div className="grid grid-cols-3 gap-2">
              {form.amounts.map((value, index) => <input key={index} aria-label={`Monto ${index + 1}`} inputMode="decimal" disabled={!canEdit} value={value} onChange={(e) => setForm({ ...form, amounts: form.amounts.map((old, i) => (i === index ? cleanAmount(e.target.value) : old)) })} className={inputClass} />)}
            </div>
          </fieldset>
          <div className="flex items-center justify-between gap-4">
            <span><span className="block text-sm font-bold text-slate-800">Permitir otro monto</span><span className="block text-xs text-slate-500">El cliente escribe cuánto quiere regalar.</span></span>
            <Switch checked={form.free} disabled={!canEdit} onChange={(free) => setForm({ ...form, free })} label="Permitir otro monto" />
          </div>
          {form.free && <div className="grid grid-cols-2 gap-3">{number('og-min', 'Desde', 'min')}{number('og-max', 'Hasta', 'max', `Máximo ${money(data.limits.max_amount, data.currency)}`)}</div>}
          {number('og-daily', 'Cuánto puede comprar una persona por día', 'daily', `Frena compras con tarjetas robadas. Máximo ${money(data.limits.max_daily, data.currency)}.`)}
          <div>
            <label className={labelClass} htmlFor="og-refund">Días para pedir la devolución si nadie la usó</label>
            <input id="og-refund" inputMode="numeric" required disabled={!canEdit} value={form.refund} onChange={(e) => setForm({ ...form, refund: e.target.value.replace(/\D/g, '').slice(0, 3) })} className={inputClass} />
            <p className="text-xs text-slate-500 mt-1">Se lo decimos a quien compra. Después de ese plazo, tú decides. La devuelves desde la venta, por el mismo medio con que pagó.</p>
          </div>
          {data.branches.length > 1 && <Select label="Sede donde se registran estas ventas" clearable={false} disabled={!canEdit} value={form.branch || data.branches[0].id} options={data.branches.map((b) => ({ value: b.id, label: b.name }))} onChange={(e) => setForm({ ...form, branch: String(e.target.value) })} />}
          <p className="text-xs text-slate-500">Vencen {data.validity_days > 0 ? `${data.validity_days} días después de entregarlas` : 'nunca'}; eso se cambia en las reglas de las gift cards. {data.limits.hold_hours > 0 ? `La primera compra de cada persona se puede usar ${data.limits.hold_hours} horas después.` : ''}</p>
          <ErrorAlert message={error} />
          {canEdit && <DrawerFooter look="modern" onCancel={onClose} saving={saving} submitLabel="Guardar" />}
        </form>
      )}
    </FormDrawer>
  );
}
