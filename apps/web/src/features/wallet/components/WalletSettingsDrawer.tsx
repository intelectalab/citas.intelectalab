'use client';

import { useEffect, useState } from 'react';
import { Loader2, Settings2 } from 'lucide-react';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert } from '@/app/components/common/Alert';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { money } from '@/features/sales/sales';
import { cleanDecimal, type Wallet } from '../wallet';

const text = (value: string | null) => (value === null ? '' : String(Number(value)));

export default function WalletSettingsDrawer({ open, wallet, onClose, onSaved }: { open: boolean; wallet: Wallet; onClose: () => void; onSaved: (wallet: Wallet) => void }) {
  const [form, setForm] = useState({ low: '', auto: false, below: '', amount: '', max: '' });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!open) return;
    setError('');
    setForm({ low: text(wallet.low_alert_at), auto: wallet.auto_topup, below: text(wallet.auto_below), amount: text(wallet.auto_amount), max: text(wallet.auto_month_max) });
  }, [open, wallet]);

  if (!open) return null;

  const hasCard = Boolean(wallet.options?.card);
  const complete = !form.auto || (form.below !== '' && form.amount !== '' && form.max !== '');

  const save = async () => {
    try {
      setBusy(true);
      setError('');
      const res = await api.put<Wallet>('/wallet/settings', {
        low_alert_at: Number(form.low || 0),
        auto_topup: form.auto,
        ...(form.auto ? { auto_below: Number(form.below), auto_amount: Number(form.amount), auto_month_max: Number(form.max) } : {}),
      });
      onSaved(res.data);
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally {
      setBusy(false);
    }
  };

  const field = (id: string, label: string, key: 'low' | 'below' | 'amount' | 'max', hint?: string) => (
    <div>
      <label className={labelClass} htmlFor={id}>{label}</label>
      <input id={id} inputMode="decimal" value={form[key]} onChange={(e) => setForm({ ...form, [key]: cleanDecimal(e.target.value) })} className={inputClass} />
      {hint && <p className="text-xs text-slate-500 mt-1">{hint}</p>}
    </div>
  );

  return (
    <FormDrawer isOpen onClose={onClose} title="Avisos y recarga automática" subtitle="Para que tus campañas no se queden sin saldo" icon={<Settings2 size={18} />}>
      <div className="space-y-4" data-wallet-settings-form>
        {field('ws-low', 'Avísame cuando me quede', 'low', 'Te avisamos una vez al llegar a ese monto y otra si se acaba.')}
        <div className="flex items-center justify-between gap-4 rounded-xl border border-slate-200 px-4 py-3">
          <span>
            <span className="block text-sm font-semibold text-slate-800">Recarga automática</span>
            <span className="block text-xs text-slate-500 mt-0.5">{hasCard || form.auto ? 'Cobramos a tu tarjeta guardada cuando el saldo baja. Si el cobro no pasa, se apaga y te avisamos.' : 'Necesitas una tarjeta guardada. La agregas en Empresa → Tu plan.'}</span>
          </span>
          <Switch checked={form.auto} disabled={!hasCard && !form.auto} onChange={(on) => setForm({ ...form, auto: on })} label="Recarga automática" />
        </div>
        {form.auto && (
          <div className="space-y-4" data-wallet-auto>
            {field('ws-below', 'Cuando el saldo baje de', 'below')}
            {field('ws-amount', 'Recargar', 'amount')}
            {field('ws-max', 'Máximo al mes', 'max', 'Nunca cobramos más que esto en un mes con la recarga automática.')}
            {complete && <p className="text-xs text-brand-ink bg-brand-soft/15 border border-brand-soft/50 rounded-xl px-4 py-2.5">Al guardar, autorizas cobrar {money(form.amount, wallet.currency)} a tu tarjeta cada vez que el saldo baje de {money(form.below, wallet.currency)}, hasta {money(form.max, wallet.currency)} al mes.</p>}
          </div>
        )}
        <ErrorAlert message={error} />
        <button type="button" data-wallet-settings-save disabled={busy || !complete} onClick={save} className="w-full flex items-center justify-center gap-2 px-5 py-3 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">
          {busy && <Loader2 size={15} className="animate-spin" />} Guardar
        </button>
      </div>
    </FormDrawer>
  );
}
