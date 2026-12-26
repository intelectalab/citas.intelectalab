'use client';

import { useEffect, useState } from 'react';
import { Loader2, Wallet as WalletIcon } from 'lucide-react';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import OptionCard from '@/app/components/common/OptionCard';
import { PagedList } from '@/app/components/common/Pager';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { money, momentOf } from '@/features/sales/sales';
import type { SaldoSchemas } from '@/types/panel';
import { cleanDecimal, signedMoney } from '../wallet';

type TenantWallet = SaldoSchemas['TenantWallet'];

const MODES = [
  { id: 'bonus', label: 'Regalar saldo', hint: 'Cortesía: no se cobra ni lleva comprobante.' },
  { id: 'add', label: 'Sumar por ajuste', hint: 'Corrige un error a favor del negocio.' },
  { id: 'subtract', label: 'Restar por ajuste', hint: 'Corrige un saldo que se sumó de más.' },
] as const;

export default function TenantWalletDrawer({ tenant, onClose, onChanged }: { tenant: { id: string; name: string } | null; onClose: () => void; onChanged: () => void }) {
  const [data, setData] = useState<TenantWallet | null>(null);
  const [mode, setMode] = useState<(typeof MODES)[number]['id']>('bonus');
  const [amount, setAmount] = useState('');
  const [note, setNote] = useState('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  const id = tenant?.id;

  useEffect(() => {
    if (!id) return;
    let live = true;
    setData(null);
    setMode('bonus');
    setAmount('');
    setNote('');
    setError('');
    setNotice('');
    api.get<TenantWallet>(`/admin/tenants/${id}/wallet`)
      .then((res) => { if (live) setData(res.data); })
      .catch((err) => { if (live) setError(apiError(err, 'No se pudo cargar el saldo.')); });
    return () => { live = false; };
  }, [id]);

  if (!tenant) return null;

  const save = async () => {
    try {
      setBusy(true);
      setError('');
      const res = await api.post<TenantWallet>(`/admin/tenants/${tenant.id}/wallet/adjust`, { kind: mode === 'bonus' ? 'bonus' : 'adjust', amount: mode === 'subtract' ? `-${amount}` : amount, note: note.trim() });
      setData(res.data);
      setAmount('');
      setNote('');
      setNotice('Listo: el saldo quedó actualizado y registrado en la bitácora.');
      onChanged();
    } catch (err) {
      setError(apiError(err, 'No se pudo cambiar el saldo.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <FormDrawer isOpen onClose={onClose} title={tenant.name} subtitle={data ? `Saldo disponible: ${money(data.available, data.currency)}` : 'Saldo para correos'} icon={<WalletIcon size={18} />}>
      <div className="space-y-4" data-tenant-wallet>
        <SuccessAlert message={notice} />
        <div className="space-y-2" role="radiogroup" aria-label="Qué quieres hacer">
          {MODES.map((item) => (
            <OptionCard key={item.id} type="button" role="radio" aria-checked={mode === item.id} selected={mode === item.id} data-adjust-mode={item.id} onClick={() => setMode(item.id)} className="w-full text-left rounded-xl border px-4 py-2.5">
              <span className="block text-sm font-bold text-brand-ink">{item.label}</span>
              <span className="block text-xs text-slate-500">{item.hint}</span>
            </OptionCard>
          ))}
        </div>
        <div><label className={labelClass} htmlFor="tw-amount">Monto</label><input id="tw-amount" inputMode="decimal" value={amount} onChange={(e) => setAmount(cleanDecimal(e.target.value))} className={inputClass} /></div>
        <div><label className={labelClass} htmlFor="tw-note">Motivo</label><input id="tw-note" maxLength={200} value={note} onChange={(e) => setNote(e.target.value)} className={inputClass} placeholder="El negocio lo verá en sus movimientos" /></div>
        <ErrorAlert message={error} />
        <button type="button" data-adjust-save disabled={busy || !(Number(amount) > 0) || note.trim().length < 5} onClick={save} className="w-full flex items-center justify-center gap-2 px-5 py-3 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">{busy && <Loader2 size={15} className="animate-spin" />} Guardar</button>
        {data && (
          <section className="rounded-2xl border border-slate-200" data-tenant-moves>
            <h3 className="px-5 py-3 text-sm font-bold text-brand-ink border-b border-slate-100">Últimos movimientos</h3>
            <PagedList items={data.moves.items} empty="Todavía no hay movimientos." renderRow={(row) => (
              <li key={row.id} className="flex items-center gap-3 px-5 py-2.5">
                <span className="flex-1 min-w-0"><span className="block text-sm font-semibold text-slate-800">{row.label}</span><span className="block text-xs text-slate-500">{momentOf(row.created_at)}{row.note ? ` · ${row.note}` : ''}</span></span>
                <span className="text-sm font-bold text-slate-800 tabular-nums">{signedMoney(row.amount, data.currency)}</span>
              </li>
            )} />
          </section>
        )}
      </div>
    </FormDrawer>
  );
}
