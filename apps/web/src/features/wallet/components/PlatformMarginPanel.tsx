'use client';

import { useState } from 'react';
import Link from 'next/link';
import { Download, Loader2, TrendingUp } from 'lucide-react';
import { ErrorAlert, LoadError } from '@/app/components/common/Alert';
import DateField from '@/app/components/common/DateField';
import SectionTitle from '@/app/components/common/SectionTitle';
import { DataTable, type Column } from '@/app/components/ui/table/DataTable';
import { toISO } from '@/app/components/ui/table/dateFilters';
import { downloadBlob } from '@/app/components/ui/table/exportTable';
import { apiError, formatDate } from '@/features/appointments/appointments';
import { outlineClass, plural } from '@/features/dashboard/home/shared';
import { money } from '@/features/sales/sales';
import { useLoad } from '@/hooks/useLoad';
import { api } from '@/lib/axios';
import type { SaldoSchemas } from '@/types/panel';

type Margin = SaldoSchemas['MessageMargin'];

interface Row { id: string; name: string; whatsapp: number; meta: string; emails: number; charged: string; cost: string; margin: string; included: number; includedCost: string }

const card = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5 space-y-4';
const total = (value: string) => Number(value).toFixed(2);
const monthName = (month: string) => {
  const text = new Date(`${month.slice(0, 7)}-15T12:00:00`).toLocaleDateString('es-PE', { month: 'long', year: 'numeric' });
  return text.charAt(0).toUpperCase() + text.slice(1);
};

export const mergeTenants = (data: Margin): Row[] => {
  const rows = new Map<string, Row>();
  const row = (id: string, name: string) => {
    if (!rows.has(id)) rows.set(id, { id, name, whatsapp: 0, meta: '0', emails: 0, charged: '0', cost: '0', margin: '0', included: 0, includedCost: '0' });
    return rows.get(id)!;
  };
  data.by_tenant.forEach((item) => Object.assign(row(item.id, item.name), { emails: item.sent, charged: item.charged, cost: item.cost, margin: item.margin_net, included: item.included, includedCost: item.included_cost }));
  data.whatsapp.by_tenant.forEach((item) => Object.assign(row(item.id, item.name), { whatsapp: item.sent, meta: item.approx_cost }));
  return [...rows.values()].sort((a, b) => Number(b.margin) - Number(a.margin) || b.whatsapp - a.whatsapp || a.name.localeCompare(b.name));
};

export default function PlatformMarginPanel() {
  const today = toISO(new Date());
  const [from, setFrom] = useState(`${today.slice(0, 7)}-01`);
  const [to, setTo] = useState(today);
  const [exporting, setExporting] = useState(false);
  const [exportError, setExportError] = useState('');
  const params = { from, to };
  const { data, error, reload } = useLoad(() => api.get<Margin>('/admin/message-margin', { params }).then((res) => res.data), [from, to], (err) => apiError(err, 'No se pudo cargar la ganancia.'));

  const download = async () => {
    try {
      setExporting(true);
      setExportError('');
      const res = await api.get('/admin/message-margin/export', { params, responseType: 'blob' });
      downloadBlob(res.data as Blob, `mensajeria-y-ganancia-${from}-al-${to}.xlsx`);
    } catch (err) {
      setExportError(apiError(err, 'No se pudo descargar el Excel.'));
    } finally {
      setExporting(false);
    }
  };

  const figures = data ? [
    { id: 'charged', label: 'Cobrado por correos', value: money(total(data.charged), data.currency), note: `${data.sent.toLocaleString('es-PE')} ${data.sent === 1 ? 'correo cobrado' : 'correos cobrados'}`, tone: 'border-t-[var(--brand-link)]' },
    { id: 'cost', label: 'Lo que te cuesta', value: money(total(data.cost), data.currency), note: 'esos mismos correos', tone: 'border-t-coral-brand' },
    { id: 'margin', label: 'Tu ganancia, sin IGV', value: money(total(data.margin_net), data.currency), note: Number(data.margin_net) < 0 ? 'estás perdiendo dinero' : 'cobrado, menos IGV y costo', tone: 'border-t-emerald-600' },
  ] : [];

  const columns: Column<Row>[] = [
    { header: 'Negocio', cell: (row) => <Link key={`n-${row.id}`} href={`/admin/tenants/${row.id}`} className="text-sm font-semibold text-slate-800 hover:text-brand-accent hover:underline">{row.name}</Link> },
    { header: 'WhatsApp', cell: (row) => <span key={`w-${row.id}`} className="text-sm text-slate-700 tabular-nums">{row.whatsapp.toLocaleString('es-PE')}</span> },
    { header: 'Le paga a Meta (aprox.)', cell: (row) => <span key={`m-${row.id}`} className="text-sm text-slate-700 tabular-nums whitespace-nowrap">{money(total(row.meta), data?.currency)}</span> },
    { header: 'Correos cobrados', cell: (row) => <span key={`e-${row.id}`} className="text-sm text-slate-700 tabular-nums">{row.emails.toLocaleString('es-PE')}{row.included > 0 && <span className="block text-xs text-slate-500">+ {row.included.toLocaleString('es-PE')} de su plan</span>}</span> },
    { header: 'Te pagó', cell: (row) => <span key={`c-${row.id}`} className="text-sm text-slate-700 tabular-nums whitespace-nowrap">{money(total(row.charged), data?.currency)}</span> },
    { header: 'Tu ganancia', cell: (row) => <span key={`g-${row.id}`} className={`text-sm font-bold tabular-nums whitespace-nowrap ${Number(row.margin) < 0 ? 'text-rose-700' : 'text-slate-800'}`}>{money(total(row.margin), data?.currency)}</span> },
  ];

  const months: Column<Margin['by_month'][number]>[] = [
    { header: 'Mes', cell: (row) => <span key={`n-${row.month}`} className="text-sm font-semibold text-slate-800 whitespace-nowrap">{monthName(row.month)}</span> },
    { header: 'Correos cobrados', cell: (row) => <span key={`s-${row.month}`} className="text-sm text-slate-700 tabular-nums">{row.sent.toLocaleString('es-PE')}</span> },
    { header: 'Cobrado', cell: (row) => <span key={`c-${row.month}`} className="text-sm text-slate-700 tabular-nums whitespace-nowrap">{money(total(row.charged), data?.currency)}</span> },
    { header: 'Costo', cell: (row) => <span key={`k-${row.month}`} className="text-sm text-slate-700 tabular-nums whitespace-nowrap">{money(total(row.cost), data?.currency)}</span> },
    { header: 'Ganancia sin IGV', cell: (row) => <span key={`g-${row.month}`} className="text-sm font-bold text-slate-800 tabular-nums whitespace-nowrap">{money(total(row.margin_net), data?.currency)}</span> },
  ];

  const rows = data ? mergeTenants(data) : [];

  return (
    <div className="space-y-5" data-message-margin>
      <section className={card}>
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <SectionTitle><TrendingUp size={16} className="text-brand-accent" /> Ganancia</SectionTitle>
            <p className="text-sm text-slate-600 mt-1">Cada negocio paga sus WhatsApp a Meta. Tú cobras los correos, y la ganancia ya descuenta el IGV.</p>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            <DateField ariaLabel="Desde" size="compact" className="w-full sm:w-40" value={from} max={to} onChange={(value) => value && setFrom(value)} />
            <DateField ariaLabel="Hasta" size="compact" className="w-full sm:w-40" value={to} min={from} max={today} align="right" onChange={(value) => value && setTo(value)} />
            <button type="button" data-margin-export disabled={exporting || !data} onClick={download} className={outlineClass}>{exporting ? <Loader2 size={15} className="animate-spin" /> : <Download size={15} />} Excel</button>
          </div>
        </div>
        <ErrorAlert message={exportError} />
        {error && <LoadError message={error} onRetry={reload} />}
        {!data && !error && <p className="text-sm text-slate-500">Calculando...</p>}
        {data && (
          <>
            <dl className="grid grid-cols-1 sm:grid-cols-3 gap-3">
              {figures.map((item) => (
                <div key={item.id} data-margin={item.id} className={`rounded-xl border border-slate-200 border-t-4 ${item.tone} px-4 py-3`}>
                  <dt className="text-sm text-slate-600">{item.label}</dt>
                  <dd className="text-2xl font-bold text-brand-ink tabular-nums mt-0.5">{item.value}</dd>
                  <dd className="text-xs text-slate-500">{item.note}</dd>
                </div>
              ))}
            </dl>
            <ul className="text-sm text-slate-600 space-y-1">
              <li data-margin-included>Correos que ya vienen en sus planes: <b className="text-slate-800 tabular-nums">{data.included.toLocaleString('es-PE')}</b>. Te costaron {money(total(data.included_cost), data.currency)}, que cubre el precio del plan. No están en la ganancia de arriba.</li>
              <li data-margin-whatsapp>WhatsApp enviados por los negocios: <b className="text-slate-800 tabular-nums">{data.whatsapp.sent.toLocaleString('es-PE')}</b>. Le pagan a Meta cerca de {money(total(data.whatsapp.approx_cost), data.currency)}. No sale de su saldo ni es ganancia tuya.</li>
              {!data.enabled && <li className="text-amber-800">El saldo para correos está apagado: por ahora los negocios no lo ven.</li>}
            </ul>
          </>
        )}
      </section>

      {data && (
        <DataTable<Row> title="Consumo por negocio" columns={columns} data={rows} getItemKey={(row) => row.id} entityLabel={rows.length === 1 ? 'negocio' : 'negocios'} exportTitle="Consumo por negocio" exportScreen="message-margin" exportColumns={[
          { header: 'Negocio', value: (row) => row.name },
          { header: 'WhatsApp', value: (row) => row.whatsapp, type: 'number', total: true },
          { header: 'Le paga a Meta (aprox.)', value: (row) => Number(row.meta), type: 'number', total: true },
          { header: 'Correos cobrados', value: (row) => row.emails, type: 'number', total: true },
          { header: 'Correos de su plan', value: (row) => row.included, type: 'number', total: true },
          { header: 'Te pagó', value: (row) => Number(row.charged), type: 'number', total: true },
          { header: 'Costo', value: (row) => Number(row.cost), type: 'number', total: true },
          { header: 'Tu ganancia', value: (row) => Number(row.margin), type: 'number', total: true },
        ]} />
      )}

      {data && data.by_month.length > 1 && (
        <DataTable<Margin['by_month'][number]> title="Mes a mes" columns={months} data={data.by_month} getItemKey={(row) => row.month} entityLabel="meses" />
      )}

      {data?.addon && (
        <section className={card} data-margin-addon>
          <SectionTitle>{data.addon.name}</SectionTitle>
          <p className="text-sm text-slate-600">{plural(data.addon.items.length, 'negocio lo tiene', 'negocios lo tienen')} · te deja <b className="text-slate-800 tabular-nums">{money(total(data.addon.monthly), data.addon.currency)}</b> al mes. En estas fechas entraron {data.addon.joined} y salieron {data.addon.left}.</p>
          {data.addon.items.length > 0 && (
            <ul className="divide-y divide-slate-100">
              {data.addon.items.map((item) => (
                <li key={item.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                  <Link href={`/admin/tenants/${item.id}`} className="font-semibold text-slate-800 hover:underline">{item.name}</Link>
                  <span className="text-slate-600">{money(total(item.monthly), data.addon!.currency)} al mes · desde el {formatDate(toISO(new Date(item.since)), { day: 'numeric', month: 'short', year: 'numeric' })}{item.ends_at ? ` · termina el ${formatDate(toISO(new Date(item.ends_at)), { day: 'numeric', month: 'short' })}` : ''}</span>
                </li>
              ))}
            </ul>
          )}
          <div data-margin-offer>
            <h3 className="text-sm font-bold text-brand-ink">A quién ofrecérselo</h3>
            <p className="text-xs text-slate-500">No lo tienen y {data.addon.min_inactive} o más de sus clientes dejaron de venir.</p>
            {data.addon.offer.length === 0 ? <p className="text-sm text-slate-500 mt-2">Ninguno por ahora.</p> : (
              <ul className="divide-y divide-slate-100 mt-1">
                {data.addon.offer.map((item) => (
                  <li key={item.id} className="flex items-center justify-between gap-2 py-2 text-sm">
                    <Link href={`/admin/tenants/${item.id}`} className="font-semibold text-slate-800 hover:underline">{item.name}</Link>
                    <span className="text-slate-600">{item.inactive.toLocaleString('es-PE')} clientes sin volver</span>
                  </li>
                ))}
              </ul>
            )}
          </div>
        </section>
      )}
    </div>
  );
}
