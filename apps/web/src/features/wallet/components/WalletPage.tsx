'use client';

import { useCallback, useEffect, useState } from 'react';
import { BellRing, Mail, RefreshCw, Settings2, Wallet as WalletIcon } from 'lucide-react';
import Badge from '@/app/components/common/Badge';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { DataTable, type Column, type FilterConfig } from '@/app/components/ui/table/DataTable';
import type { DateRange } from '@/app/components/ui/table/dateFilters';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import { useReadOnly } from '@/hooks/useReadOnly';
import { apiError } from '@/features/appointments/appointments';
import { PAYMENT_STATUS } from '@/features/billing/billing';
import { money, momentOf } from '@/features/sales/sales';
import type { SaldoSchemas } from '@/types/panel';
import { MOVE_KINDS, signedMoney, unitMoney, type Wallet, type WalletMove } from '../wallet';
import TopupDrawer from './TopupDrawer';
import WalletSettingsDrawer from './WalletSettingsDrawer';

const card = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5';

export default function WalletPage() {
  const { can } = useAuth();
  const { readOnly, reason } = useReadOnly();
  const [wallet, setWallet] = useState<Wallet | null>(null);
  const [moves, setMoves] = useState<WalletMove[]>([]);
  const [cursor, setCursor] = useState<string | null>(null);
  const [kind, setKind] = useState('');
  const [range, setRange] = useState<DateRange | null>(null);
  const [error, setError] = useState('');
  const [movesError, setMovesError] = useState('');
  const [notice, setNotice] = useState('');
  const [panel, setPanel] = useState<'' | 'topup' | 'settings'>('');
  const [more, setMore] = useState(false);

  const loadWallet = useCallback(() => api.get<Wallet>('/wallet')
    .then((res) => { setWallet(res.data); setError(''); return res.data; })
    .catch((err) => { setError(apiError(err, 'No se pudo cargar tu saldo.')); return null; }), []);

  const loadMoves = useCallback((from: string | null = null) => api.get<SaldoSchemas['WalletMoves']>('/wallet/moves', {
    params: { limit: 200, ...(kind ? { kind } : {}), ...(range ? { from: range.from, to: range.to } : {}), ...(from ? { cursor: from } : {}) },
  })
    .then((res) => { setMoves((current) => (from ? [...current, ...res.data.items] : res.data.items)); setCursor(res.data.next_cursor); setMovesError(''); })
    .catch((err) => setMovesError(apiError(err, 'No se pudieron cargar los movimientos.'))), [kind, range]);

  useEffect(() => { loadMoves(); }, [loadMoves]);

  useEffect(() => {
    const back = new URLSearchParams(window.location.search).get('recarga') === 'pago';
    if (back) setNotice('Revisando tu pago...');
    loadWallet().then((data) => {
      if (!back) return;
      window.history.replaceState(null, '', '/wallet');
      const last = data?.topups[0];
      if (last?.status === 'paid') setNotice('Listo: recibimos tu pago y ya está en tu saldo.');
      else if (last?.status === 'failed') { setNotice(''); setError(last.message ?? 'El pago fue rechazado. Tu saldo sigue igual. Prueba con otro medio.'); }
      else setNotice('La pasarela aún no nos confirma. Si ya pagaste, en unos minutos se verá aquí.');
    });
  }, [loadWallet]);

  const done = (message: string) => {
    setPanel('');
    setNotice(message);
    loadWallet();
    loadMoves();
  };

  if (!wallet) {
    return error ? <ErrorAlert message={error} /> : <p className="text-sm text-slate-500">Cargando tu saldo...</p>;
  }

  const currency = wallet.currency;
  const waiting = wallet.topups.filter((row) => ['pending', 'review', 'rejected'].includes(row.status));
  const low = Number(wallet.available) <= Number(wallet.low_alert_at);

  const columns: Column<WalletMove>[] = [
    { header: 'Fecha', cell: (row) => <span key={`d-${row.id}`} className="text-sm text-slate-600 whitespace-nowrap">{momentOf(row.created_at)}</span> },
    {
      header: 'Movimiento',
      cell: (row) => (
        <div key={`m-${row.id}`} className="max-w-[24rem]">
          <span className="block text-sm font-semibold text-slate-800">{row.label}</span>
          {row.note && <span className="block text-xs text-slate-500">{row.note}</span>}
        </div>
      ),
    },
    { header: 'Monto', cell: (row) => <span key={`a-${row.id}`} className={`text-sm font-bold tabular-nums whitespace-nowrap ${Number(row.amount) > 0 ? 'text-emerald-700' : 'text-slate-800'}`}>{signedMoney(row.amount, currency)}</span> },
    { header: 'Saldo después', cell: (row) => <span key={`b-${row.id}`} className="text-sm text-slate-700 tabular-nums whitespace-nowrap">{unitMoney(row.balance_after, currency)}</span> },
  ];

  const filterConfigs: FilterConfig[] = [{ id: 'kind', label: 'Tipo', type: 'select', options: MOVE_KINDS }];

  return (
    <div className="space-y-4" data-wallet>
      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />
      {wallet.paused && <ErrorAlert message="Tu saldo está en pausa mientras lo revisamos. Las campañas por correo esperan; los avisos de tus citas siguen saliendo." />}

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
        <section className={`${card} lg:col-span-2 space-y-4`} data-wallet-balance>
          <div className="flex flex-wrap items-start justify-between gap-4">
            <div>
              <h1 className="flex items-center gap-2 text-sm font-bold text-brand-ink"><WalletIcon size={16} className="text-brand-accent" /> Saldo para correos</h1>
              <p className="text-4xl font-black text-brand-ink tabular-nums mt-1" data-wallet-available>{money(wallet.available, currency)}</p>
              {Number(wallet.reserved) > 0 && <p className="text-xs text-slate-500 mt-1" data-wallet-reserved>Además, {money(wallet.reserved, currency)} apartados para correos que están saliendo.</p>}
              {low && <p className="text-xs font-semibold text-amber-800 mt-1" data-wallet-low>{Number(wallet.available) <= 0 ? 'No te queda saldo.' : 'Te queda poco saldo.'}</p>}
            </div>
            {wallet.can_topup && wallet.options && (
              <div className="flex flex-wrap gap-2">
                <button type="button" data-wallet-settings onClick={() => setPanel('settings')} disabled={readOnly} className="inline-flex items-center gap-2 px-4 py-2.5 text-sm font-semibold text-slate-700 border border-slate-200 bg-white rounded-xl hover:bg-slate-50 disabled:opacity-50"><Settings2 size={15} /> Avisos y recarga automática</button>
                <button type="button" data-wallet-topup onClick={() => setPanel('topup')} disabled={readOnly} className="inline-flex items-center gap-2 px-5 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">Recargar</button>
              </div>
            )}
          </div>
          {readOnly && <p className="text-xs text-slate-600">{reason} Tu saldo se conserva.</p>}
          <p className="text-xs text-slate-500">Se usa solo para correos de campaña. Los avisos de tus citas son gratis y los WhatsApp te los cobra Meta en tu propia cuenta: nunca salen de aquí.</p>
        </section>

        <section className={`${card} space-y-3`} data-wallet-included>
          <h2 className="flex items-center gap-2 text-sm font-bold text-brand-ink"><Mail size={16} className="text-brand-accent" /> Correos de campaña</h2>
          {wallet.own_email ? (
            <p className="text-sm text-slate-600">Usas tu propio correo: tus campañas no gastan saldo.</p>
          ) : (
            <>
              <p className="text-sm text-slate-700">{wallet.included.limit > 0 ? <><b className="text-brand-ink">{wallet.included.left.toLocaleString('es-PE')}</b> de {wallet.included.limit.toLocaleString('es-PE')} incluidos te quedan este mes.</> : 'Tu plan no trae correos de campaña incluidos.'}</p>
              {wallet.email_price && <p className="text-xs text-slate-500">Cada correo {wallet.included.limit > 0 ? 'adicional ' : ''}cuesta {unitMoney(wallet.email_price, currency)}, con impuestos incluidos.</p>}
            </>
          )}
          <p className="flex items-start gap-2 text-xs text-slate-500">
            {wallet.auto_topup ? <RefreshCw size={13} className="shrink-0 mt-0.5" /> : <BellRing size={13} className="shrink-0 mt-0.5" />}
            <span>{wallet.auto_topup ? `Recarga automática encendida: ${money(wallet.auto_amount, currency)} cuando baje de ${money(wallet.auto_below, currency)}.` : `Te avisamos cuando te quede ${money(wallet.low_alert_at, currency)} o menos.`}</span>
          </p>
        </section>
      </div>

      {waiting.length > 0 && (
        <section className={`${card} space-y-2`} data-wallet-waiting>
          <h2 className="text-sm font-bold text-brand-ink">Recargas por confirmar</h2>
          <ul className="divide-y divide-slate-100">
            {waiting.map((row) => (
              <li key={row.payment_id} className="flex flex-wrap items-center gap-3 py-2.5 text-sm">
                <Badge tone={PAYMENT_STATUS[row.status].badge} bold>{PAYMENT_STATUS[row.status].label}</Badge>
                <span className="flex-1 min-w-0 text-slate-700">{row.method} · {momentOf(row.created_at)}{row.status === 'rejected' && row.message && <span className="block text-xs text-slate-500">{row.message}</span>}</span>
                <span className="font-bold text-slate-800 tabular-nums">{money(row.amount, row.currency)}</span>
                {row.checkout_url && <a href={row.checkout_url} className="text-xs font-semibold text-brand-accent hover:text-brand-ink">Terminar el pago</a>}
              </li>
            ))}
          </ul>
        </section>
      )}

      <DataTable<WalletMove>
        title="Movimientos"
        columns={columns}
        data={moves}
        getItemKey={(row) => row.id}
        entityLabel={moves.length === 1 ? 'movimiento' : 'movimientos'}
        filterConfigs={filterConfigs}
        filterValues={{ kind }}
        onFilterChange={(_, value) => setKind(value ?? '')}
        dateFilters={[{ id: 'created_at', label: 'Fecha', value: (row) => row.created_at, onRange: setRange }]}
        exportTitle="Movimientos del saldo"
        exportScreen="wallet-moves"
        exportColumns={[
          { header: 'Fecha', value: (row) => momentOf(row.created_at) },
          { header: 'Movimiento', value: (row) => row.label },
          { header: 'Detalle', value: (row) => row.note },
          { header: 'Monto', value: (row) => Number(row.amount), type: 'number' },
          { header: 'Saldo después', value: (row) => Number(row.balance_after), type: 'number' },
        ]}
        exportNotice={cursor ? 'Se descargan los movimientos cargados. Pulsa «Ver más antiguos» para sumar el resto.' : undefined}
        loadError={movesError}
        onRetry={() => loadMoves()}
      />
      {cursor && (
        <button type="button" data-wallet-more disabled={more} onClick={() => { setMore(true); loadMoves(cursor).finally(() => setMore(false)); }} className="mx-auto block px-4 py-2 text-sm font-semibold text-slate-700 border border-slate-200 bg-white rounded-xl hover:bg-slate-50 disabled:opacity-50">Ver más antiguos</button>
      )}

      {wallet.options && <TopupDrawer open={panel === 'topup'} wallet={wallet} options={wallet.options} onClose={() => setPanel('')} onDone={done} />}
      <WalletSettingsDrawer open={panel === 'settings'} wallet={wallet} onClose={() => setPanel('')} onSaved={(next) => { setWallet(next); setPanel(''); setNotice('Listo: guardamos tus avisos y tu recarga automática.'); }} />
    </div>
  );
}
