'use client';

import { useCallback, useEffect, useState } from 'react';
import { Coins, Loader2, Mail, Pencil, Wallet as WalletIcon } from 'lucide-react';
import Badge from '@/app/components/common/Badge';
import DateField from '@/app/components/common/DateField';
import SectionTitle from '@/app/components/common/SectionTitle';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { DataTable, type Column } from '@/app/components/ui/table/DataTable';
import { toISO } from '@/app/components/ui/table/dateFilters';
import { api } from '@/lib/axios';
import { apiError, formatDate } from '@/features/appointments/appointments';
import { money } from '@/features/sales/sales';
import type { SaldoSchemas } from '@/types/panel';
import { cleanDecimal, losesMoney, unitMoney, type MessageRate } from '../wallet';
import TenantWalletDrawer from './TenantWalletDrawer';
import PlatformMarginPanel from './PlatformMarginPanel';
import WhatsAppBrake from './WhatsAppBrake';
import GiftCardLimits from './GiftCardLimits';

const card = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5 space-y-4';

type PlatformWallet = SaldoSchemas['PlatformWallet'];

export default function PlatformMessaging() {
  const [data, setData] = useState<SaldoSchemas['MessageRates'] | null>(null);
  const [wallets, setWallets] = useState<SaldoSchemas['PlatformWallets'] | null>(null);
  const [settings, setSettings] = useState({ enabled: false, quick: '', min: '', max: '' });
  const [search, setSearch] = useState('');
  const [error, setError] = useState('');
  const [walletsError, setWalletsError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  const [editing, setEditing] = useState<MessageRate | null>(null);
  const [rate, setRate] = useState({ cost: '', price: '', valid_from: '', accept_loss: false, note: '' });
  const [rateError, setRateError] = useState('');
  const [tenant, setTenant] = useState<PlatformWallet | null>(null);

  const fill = (values: SaldoSchemas['TopupSettings']) => setSettings({ enabled: values.enabled, quick: values.quick.join(', '), min: String(values.min), max: String(values.max) });

  const load = useCallback(() => api.get<SaldoSchemas['MessageRates']>('/admin/message-rates')
    .then((res) => { setData(res.data); fill(res.data.settings); setError(''); })
    .catch((err) => setError(apiError(err, 'No se pudieron cargar las tarifas.'))), []);

  const loadWallets = useCallback(() => api.get<SaldoSchemas['PlatformWallets']>('/admin/message-wallets', { params: search.trim() ? { search: search.trim() } : {} })
    .then((res) => { setWallets(res.data); setWalletsError(''); })
    .catch((err) => setWalletsError(apiError(err, 'No se pudo cargar el saldo de los negocios.'))), [search]);

  useEffect(() => { load(); }, [load]);

  useEffect(() => {
    const timer = window.setTimeout(loadWallets, 250);
    return () => window.clearTimeout(timer);
  }, [loadWallets]);

  if (!data) return error ? <ErrorAlert message={error} /> : <p className="text-sm text-slate-500">Cargando mensajería...</p>;

  const saveSettings = async () => {
    try {
      setBusy(true);
      setError('');
      setNotice('');
      const res = await api.put<SaldoSchemas['TopupSettings']>('/admin/message-settings', { enabled: settings.enabled, quick: settings.quick.split(',').map((item) => Number(item.trim())).filter(Boolean), min: Number(settings.min), max: Number(settings.max) });
      fill(res.data);
      setNotice(res.data.enabled ? 'Listo: los negocios ya ven su saldo y pueden recargar.' : 'Listo: el saldo está apagado y los negocios no lo ven.');
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally {
      setBusy(false);
    }
  };

  const start = (row: MessageRate) => {
    setRateError('');
    setRate({ cost: String(Number(row.cost)), price: row.channel === 'email' ? String(Number(row.price)) : '', valid_from: '', accept_loss: false, note: '' });
    setEditing(row);
  };

  const saveRate = async () => {
    if (!editing) return;
    try {
      setBusy(true);
      setRateError('');
      const res = await api.post<MessageRate>('/admin/message-rates', {
        channel: editing.channel, category: editing.category, cost: rate.cost, note: rate.note || null, valid_from: rate.valid_from || null,
        ...(editing.channel === 'email' ? { price: rate.price, accept_loss: rate.accept_loss } : {}),
      });
      setEditing(null);
      setNotice(res.data.scheduled ? `Listo: la tarifa nueva empieza el ${formatDate(toISO(new Date(res.data.valid_from)), { day: 'numeric', month: 'long', year: 'numeric' })}.` : 'Listo: la tarifa nueva ya está vigente.');
      load();
    } catch (err) {
      setRateError(apiError(err, 'No se pudo guardar la tarifa.'));
    } finally {
      setBusy(false);
    }
  };

  const loss = editing?.channel === 'email' && losesMoney(rate.price, rate.cost, data.tax_rate);

  const rateColumns: Column<MessageRate>[] = [
    { header: 'Mensaje', cell: (row) => <div key={`l-${row.id}`}><span className="block text-sm font-semibold text-slate-800">{row.label}</span><span className="block text-xs text-slate-500">{row.channel === 'email' ? 'Se cobra del saldo' : 'Lo cobra Meta al negocio · costo aproximado'}</span></div> },
    { header: 'Costo', cell: (row) => <span key={`c-${row.id}`} className="text-sm text-slate-700 tabular-nums whitespace-nowrap">{unitMoney(row.cost, row.currency)}</span> },
    { header: 'Precio', cell: (row) => <span key={`p-${row.id}`} className="text-sm font-bold text-slate-800 tabular-nums whitespace-nowrap">{row.channel === 'email' ? unitMoney(row.price, row.currency) : '—'}</span> },
    { header: 'Ganas sin IGV', cell: (row) => <span key={`g-${row.id}`} className={`text-sm tabular-nums whitespace-nowrap ${Number(row.margin_net ?? 0) < 0 ? 'text-rose-700 font-bold' : 'text-slate-700'}`}>{row.margin_net === null ? '—' : unitMoney(Number(row.margin_net).toFixed(4), row.currency)}</span> },
    { header: 'Vigencia', cell: (row) => <span key={`v-${row.id}`} className="text-sm text-slate-600 whitespace-nowrap">{row.scheduled && <Badge tone="bg-sky-50 text-sky-700" nowrap>Programada</Badge>} Desde el {formatDate(toISO(new Date(row.valid_from)), { day: 'numeric', month: 'short', year: 'numeric' })}</span> },
  ];

  const walletColumns: Column<PlatformWallet>[] = [
    { header: 'Negocio', cell: (row) => <button key={`n-${row.id}`} type="button" data-wallet-tenant={row.id} onClick={() => setTenant(row)} className="text-sm font-semibold text-slate-800 hover:text-brand-accent text-left">{row.name}</button> },
    { header: 'Saldo', cell: (row) => <span key={`b-${row.id}`} className="text-sm font-bold text-slate-800 tabular-nums whitespace-nowrap">{money(row.balance, row.currency)}</span> },
    { header: 'Apartado', cell: (row) => <span key={`r-${row.id}`} className="text-sm text-slate-600 tabular-nums whitespace-nowrap">{money(row.reserved, row.currency)}</span> },
    { header: 'Recarga automática', cell: (row) => <span key={`a-${row.id}`} className="text-sm text-slate-600">{row.auto_topup ? 'Encendida' : 'Apagada'}</span> },
    { header: 'Estado', cell: (row) => <Badge key={`s-${row.id}`} tone={row.paused ? 'bg-amber-50 text-amber-800' : 'bg-emerald-50 text-emerald-700'} nowrap>{row.paused ? 'En pausa' : 'Al día'}</Badge> },
  ];

  return (
    <div className="space-y-5" data-platform-messaging>
      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />

      <PlatformMarginPanel />

      <section className={card} data-message-settings>
        <SectionTitle><WalletIcon size={16} className="text-brand-accent" /> Saldo para correos</SectionTitle>
        <div className="flex items-center justify-between gap-4 rounded-xl border border-slate-200 px-4 py-3">
          <span>
            <span className="block text-sm font-semibold text-slate-800">Los negocios pueden ver y recargar su saldo</span>
            <span className="block text-xs text-slate-500 mt-0.5">Enciéndelo cuando las campañas ya descuenten del saldo. Antes de eso podrían recargar sin tener en qué usarlo.</span>
          </span>
          <Switch checked={settings.enabled} onChange={(enabled) => setSettings({ ...settings, enabled })} label="Los negocios pueden ver y recargar su saldo" />
        </div>
        <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
          <div><label className={labelClass} htmlFor="ms-quick">Montos sugeridos</label><input id="ms-quick" value={settings.quick} onChange={(e) => setSettings({ ...settings, quick: e.target.value.replace(/[^\d, ]/g, '') })} className={inputClass} /><p className="text-xs text-slate-500 mt-1">Hasta 4, separados por comas.</p></div>
          <div><label className={labelClass} htmlFor="ms-min">Recarga mínima</label><input id="ms-min" inputMode="numeric" value={settings.min} onChange={(e) => setSettings({ ...settings, min: e.target.value.replace(/\D/g, '') })} className={inputClass} /></div>
          <div><label className={labelClass} htmlFor="ms-max">Recarga máxima</label><input id="ms-max" inputMode="numeric" value={settings.max} onChange={(e) => setSettings({ ...settings, max: e.target.value.replace(/\D/g, '') })} className={inputClass} /></div>
        </div>
        <button type="button" data-message-settings-save disabled={busy} onClick={saveSettings} className="inline-flex items-center gap-2 px-5 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">{busy && !editing && <Loader2 size={15} className="animate-spin" />} Guardar</button>
      </section>

      <section className={card} data-message-rates>
        <SectionTitle><Coins size={16} className="text-brand-accent" /> Tarifas vigentes</SectionTitle>
        <ul className="divide-y divide-slate-100">
          {[...data.current].sort((a, b) => Number(b.channel === 'email') - Number(a.channel === 'email')).map((row) => (
            <li key={row.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 py-3" data-rate={`${row.channel}:${row.category}`}>
              <span className="flex-1 min-w-[12rem]">
                <span className="block text-sm font-semibold text-slate-800">{row.label}</span>
                <span className="block text-xs text-slate-500">{row.channel === 'email' ? `Te cuesta ${unitMoney(row.cost, row.currency)}${row.margin_net !== null ? ` · ganas ${unitMoney(Number(row.margin_net).toFixed(4), row.currency)} sin IGV` : ''}` : 'Costo aproximado que Meta le cobra al negocio, más impuestos'}</span>
              </span>
              <span className="text-sm font-black text-brand-ink tabular-nums">{unitMoney(row.channel === 'email' ? row.price : row.cost, row.currency)}</span>
              <button type="button" data-rate-edit={`${row.channel}:${row.category}`} onClick={() => start(row)} aria-label={`Cambiar tarifa de ${row.label}`} title="Cambiar tarifa" className="p-1.5 text-slate-500 hover:text-brand-accent hover:bg-brand-soft/20 rounded-lg"><Pencil size={16} /></button>
            </li>
          ))}
        </ul>
        <p className="text-xs text-slate-500">Confirma los costos de WhatsApp con el tarifario oficial de Meta. Son solo una referencia: nunca se descuentan del saldo.</p>
      </section>

      <WhatsAppBrake />
      <GiftCardLimits />

      <DataTable<MessageRate>
        title="Historial de tarifas"
        columns={rateColumns}
        data={data.history}
        getItemKey={(row) => row.id}
        entityLabel={data.history.length === 1 ? 'tarifa' : 'tarifas'}
        exportTitle="Historial de tarifas"
        exportScreen="message-rates"
        exportColumns={[
          { header: 'Mensaje', value: (row) => row.label },
          { header: 'Costo', value: (row) => Number(row.cost), type: 'number' },
          { header: 'Precio', value: (row) => (row.channel === 'email' ? Number(row.price) : null), type: 'number' },
          { header: 'Ganancia sin IGV', value: (row) => (row.margin_net === null ? null : Number(row.margin_net)), type: 'number' },
          { header: 'Desde', value: (row) => formatDate(toISO(new Date(row.valid_from)), { day: '2-digit', month: '2-digit', year: 'numeric' }) },
          { header: 'Nota', value: (row) => row.note },
        ]}
      />

      <div className="space-y-2" data-message-wallets>
        <DataTable<PlatformWallet>
          title="Saldo de los negocios"
          columns={walletColumns}
          data={wallets?.items ?? []}
          getItemKey={(row) => row.id}
          entityLabel={wallets?.items.length === 1 ? 'negocio' : 'negocios'}
          searchTerm={search}
          onSearchChange={setSearch}
          exportTitle="Saldo de los negocios"
          exportScreen="message-wallets"
          exportColumns={[
            { header: 'Negocio', value: (row) => row.name },
            { header: 'Saldo', value: (row) => Number(row.balance), type: 'number', total: true },
            { header: 'Apartado', value: (row) => Number(row.reserved), type: 'number', total: true },
            { header: 'Disponible', value: (row) => Number(row.available), type: 'number', total: true },
          ]}
          loadError={walletsError}
          onRetry={loadWallets}
        />
        {wallets && <p className="text-xs text-slate-500 px-1">Saldo por consumir de todos los negocios: <b className="text-slate-700" data-wallet-liability>{money(wallets.liability)}</b>. Es dinero que ya te pagaron y todavía les debes en envíos. Busca por nombre para dar saldo a un negocio que aún no tiene.</p>}
      </div>

      <FormDrawer isOpen={editing !== null} onClose={() => setEditing(null)} title="Cambiar tarifa" subtitle={editing?.label} icon={<Mail size={18} />}>
        <div className="space-y-4" data-rate-form>
          <div><label className={labelClass} htmlFor="rt-cost">{editing?.channel === 'email' ? 'Cuánto te cuesta cada correo, sin IGV' : 'Costo aproximado de cada mensaje, sin IGV'}</label><input id="rt-cost" inputMode="decimal" value={rate.cost} onChange={(e) => setRate({ ...rate, cost: cleanDecimal(e.target.value, 6) })} className={inputClass} /></div>
          {editing?.channel === 'email' && (
            <>
              <div><label className={labelClass} htmlFor="rt-price">Cuánto cobras por cada correo, con IGV</label><input id="rt-price" inputMode="decimal" value={rate.price} onChange={(e) => setRate({ ...rate, price: cleanDecimal(e.target.value, 4) })} className={inputClass} /></div>
              {loss && (
                <div className="flex items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3" data-rate-loss>
                  <span className="text-sm text-amber-900">Con este precio pierdes dinero: sin IGV recibes menos de lo que te cuesta. Enciéndelo solo si quieres guardarlo así.</span>
                  <Switch checked={rate.accept_loss} onChange={(accept_loss) => setRate({ ...rate, accept_loss })} label="Guardar aunque pierda dinero" />
                </div>
              )}
            </>
          )}
          <div><span className={labelClass}>Desde cuándo</span><DateField ariaLabel="Desde cuándo" value={rate.valid_from} min={toISO(new Date())} clearable onChange={(valid_from) => setRate({ ...rate, valid_from })} placeholder="Desde ahora" />{editing?.channel === 'email' && <p className="text-xs text-slate-500 mt-1">Si subes el precio y hay negocios con saldo, debe empezar en {data.notice_days} días o más: les avisamos antes.</p>}</div>
          <div><label className={labelClass} htmlFor="rt-note">Nota (opcional)</label><input id="rt-note" maxLength={200} value={rate.note} onChange={(e) => setRate({ ...rate, note: e.target.value })} className={inputClass} placeholder="Ej. Tarifario de Meta de enero" /></div>
          <ErrorAlert message={rateError} />
          <button type="button" data-rate-save disabled={busy || rate.cost === '' || (editing?.channel === 'email' && rate.price === '') || (loss && !rate.accept_loss)} onClick={saveRate} className="w-full flex items-center justify-center gap-2 px-5 py-3 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">{busy && <Loader2 size={15} className="animate-spin" />} Guardar tarifa</button>
        </div>
      </FormDrawer>

      <TenantWalletDrawer tenant={tenant} onClose={() => setTenant(null)} onChanged={loadWallets} />
    </div>
  );
}
