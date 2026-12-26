'use client';

import { useCallback, useEffect, useState, type ReactNode } from 'react';
import Link from 'next/link';
import { MessageCircle, Phone } from 'lucide-react';
import { api } from '@/lib/axios';
import type { SitioSchemas } from '@/types/panel';
import DateField from '@/app/components/common/DateField';
import SectionTitle from '@/app/components/common/SectionTitle';
import { LoadError } from '@/app/components/common/Alert';
import { apiError } from '@/features/appointments/appointments';
import { addDays, card, limaDay, pct, waLink } from '../leads';
import { Labeled } from './ui';

type Results = SitioSchemas['LeadResults'];
type Funnel = SitioSchemas['WebFunnel'];
type Extras = SitioSchemas['FunnelExtras'];

const PAGE_LABELS: Record<string, string> = { home: 'Portada', pricing: 'Precios', business: 'Rubros', blog: 'Blog', post: 'Artículos', legal: 'Legales', signup: 'Registro' };

const duration = (hours: number | null) => {
  if (hours === null) return 'Aún sin datos';
  if (hours < 1) return `${Math.max(1, Math.round(hours * 60))} min`;
  if (hours < 48) return `${hours.toLocaleString('es-PE', { maximumFractionDigits: 1 })} h`;
  return `${(hours / 24).toLocaleString('es-PE', { maximumFractionDigits: 1 })} días`;
};

function Table({ title, head, rows, empty }: { title: string; head: string[]; rows: { key: string; cells: ReactNode[] }[]; empty: string }) {
  return (
    <section className={`${card} p-4 sm:p-5 space-y-3 min-w-0`}>
      <SectionTitle>{title}</SectionTitle>
      {rows.length === 0 ? <p className="text-sm text-slate-500">{empty}</p> : (
        <div className="overflow-x-auto" tabIndex={0} role="region" aria-label={title}>
          <table className="w-full text-sm">
            <thead><tr className="text-xs text-slate-500">{head.map((h, i) => <th key={h} className={`py-2 pr-3 last:pr-0 font-semibold ${i ? 'text-right' : 'text-left'}`}>{h}</th>)}</tr></thead>
            <tbody>{rows.map((row) => <tr key={row.key} className="border-t border-slate-100">{row.cells.map((cell, i) => <td key={i} className={`py-2 pr-3 last:pr-0 ${i ? 'text-right' : 'font-semibold text-slate-700'}`}>{cell}</td>)}</tr>)}</tbody>
          </table>
        </div>
      )}
    </section>
  );
}

const GROUP_HEAD = ['De dónde', 'Interesados', 'Pruebas', 'Pagaron', 'Pagó de cada 100'];
const groupRows = (rows: SitioSchemas['FunnelGroup'][]) => rows.map((row) => ({ key: row.key || 'none', cells: [row.label, row.leads, row.trials, row.paid, <strong key="p" className="text-brand-ink">{pct(row.paid_rate)}</strong>] }));

export default function LeadResults({ days }: { days: number }) {
  const [range, setRange] = useState(() => ({ from: addDays(1 - days), to: limaDay() }));
  const [results, setResults] = useState<Results | null>(null);
  const [funnel, setFunnel] = useState<Funnel | null>(null);
  const [extras, setExtras] = useState<Extras | null>(null);
  const [error, setError] = useState('');

  const load = useCallback(() => {
    Promise.all([api.get<Results>('/admin/web/leads/results', { params: range }), api.get<Funnel>('/admin/web/funnel', { params: range })])
      .then(([a, b]) => { setError(''); setResults(a.data); setFunnel(b.data); })
      .catch((err) => setError(apiError(err, 'No se pudieron cargar los resultados.')));
    api.get<Extras>('/admin/funnel/extras', { params: range }).then((res) => setExtras(res.data)).catch(() => setExtras(null));
  }, [range]);

  useEffect(() => { load(); }, [load]);

  const top = results?.funnel[0]?.value || 0;
  const lostTotal = results?.lost_reasons.reduce((sum, row) => sum + row.total, 0) ?? 0;

  return (
    <div className="space-y-5" data-lead-results>
      <div className="grid grid-cols-1 min-[420px]:grid-cols-2 gap-3 max-w-md">
        <Labeled label="Desde"><DateField ariaLabel="Desde" size="compact" value={range.from} max={range.to} onChange={(v) => v && setRange({ ...range, from: v })} /></Labeled>
        <Labeled label="Hasta"><DateField ariaLabel="Hasta" size="compact" value={range.to} min={range.from} onChange={(v) => v && setRange({ ...range, to: v })} /></Labeled>
      </div>
      <LoadError message={error} onRetry={load} />

      {results && funnel && (
        <>
          <section className={`${card} p-4 sm:p-5 space-y-3`} data-funnel-steps>
            <SectionTitle>Del primer contacto al pago</SectionTitle>
            {results.funnel.map((step, index) => (
              <div key={step.key} className="grid grid-cols-[6rem_1fr] sm:grid-cols-[8rem_1fr_9rem] items-center gap-3" data-funnel-step={step.key}>
                <span className="text-sm font-semibold text-slate-600">{step.label}</span>
                <div className="h-9 rounded-xl bg-slate-100 overflow-hidden"><div className="h-full min-w-fit rounded-xl bg-brand flex items-center px-3 text-white text-sm font-black" style={{ width: `${Math.min(100, Math.max(8, top ? (step.value / top) * 100 : 0))}%` }}>{step.value.toLocaleString('es-PE')}</div></div>
                <span className="col-start-2 sm:col-start-auto text-xs text-slate-500">{index === 0 ? 'Conteo anónimo' : `${pct(step.rate)} del paso anterior`}</span>
              </div>
            ))}
            <p className="text-xs text-slate-500">Se cuentan los interesados que llegaron en estas fechas y, de ellos, cuántos empezaron la prueba y cuántos pagaron.</p>
          </section>

          <div className="grid grid-cols-1 xl:grid-cols-2 gap-5">
            <Table title="Por canal" head={['Canal', ...GROUP_HEAD.slice(1)]} rows={groupRows(results.channels)} empty="Aún no hay interesados en estas fechas." />
            <Table title="Por qué se pierden" head={['Motivo', 'Interesados', 'De cada 100']} rows={results.lost_reasons.map((row) => ({ key: row.reason, cells: [row.reason, row.total, pct(Math.round((row.total * 1000) / lostTotal) / 10)] }))} empty="Nadie se marcó como perdido en estas fechas." />
            <Table title="Cuánto demora cada paso" head={['Paso', 'Lo habitual', 'Interesados medidos']} rows={results.durations.map((row) => ({ key: row.key, cells: [row.label, duration(row.hours), row.leads] }))} empty="" />
            <Table title="Por responsable" head={['Responsable', 'Activos hoy', 'Demostraciones', 'Ventas']} rows={results.owners.map((row) => ({ key: row.owner_id ?? 'none', cells: [row.name, row.active, row.demos, row.sales] }))} empty="Aún no hay interesados con responsable." />
            <Table title="Por fuente" head={GROUP_HEAD} rows={groupRows(funnel.by_source)} empty="Aún no hay interesados en estas fechas." />
            <Table title="Por rubro" head={['Rubro', ...GROUP_HEAD.slice(1)]} rows={groupRows(funnel.by_business_type)} empty="Aún no hay interesados en estas fechas." />
            <Table title="Visitas por origen" head={['Origen', 'Visitas']} rows={funnel.visits_by_source.map((row) => ({ key: row.source, cells: [row.source === 'directo' ? 'Directo o sin origen' : row.source, row.visits] }))} empty="Aún no hay visitas en estas fechas." />
            <Table title="Visitas por página" head={['Página', 'Visitas']} rows={funnel.visits_by_page.map((row) => ({ key: row.page, cells: [PAGE_LABELS[row.page] ?? row.page, row.visits] }))} empty="Aún no hay visitas en estas fechas." />
          </div>
        </>
      )}

      {extras && (
        <section className={`${card} p-4 sm:p-5 space-y-3`} data-funnel-expiring>
          <SectionTitle><Phone size={16} className="text-brand-accent" /> Pruebas que vencen en {extras.days} {extras.days === 1 ? 'día' : 'días'}</SectionTitle>
          <p className="text-xs text-slate-500">Empresas en prueba gratis que aún no guardaron tarjeta. En estas fechas llegaron {extras.chatbot} por el chat y {extras.coupon} con cupón.</p>
          {extras.expiring.length === 0 ? <p className="text-sm text-slate-500">Ninguna prueba vence en estos días.</p> : (
            <ul className="divide-y divide-slate-100">
              {extras.expiring.map((row) => (
                <li key={row.tenant_id} className="flex flex-wrap items-center gap-3 py-2.5" data-expiring={row.tenant_id}>
                  <span className="flex-1 min-w-[10rem]">
                    <Link href={`/admin/tenants/${row.tenant_id}`} className="block font-bold text-brand-ink hover:text-brand-accent">{row.name}</Link>
                    <span className="block text-xs text-slate-500">{[row.owner, row.plan, row.days_left <= 0 ? 'vence hoy' : row.days_left === 1 ? 'vence mañana' : `vence en ${row.days_left} días`].filter(Boolean).join(' · ')}</span>
                  </span>
                  {row.phone ? (
                    <span className="flex gap-2">
                      <a href={`tel:${row.phone}`} className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-bold text-white bg-brand rounded-lg hover:bg-brand-hover"><Phone size={13} /> Llamar</a>
                      <a href={waLink(row.phone)} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-bold text-emerald-700 border border-emerald-200 rounded-lg hover:bg-emerald-50"><MessageCircle size={13} /> WhatsApp</a>
                    </span>
                  ) : row.email ? <a href={`mailto:${row.email}`} className="text-xs font-semibold text-brand-accent hover:text-brand-ink">{row.email}</a> : <span className="text-xs text-slate-500">Sin celular</span>}
                </li>
              ))}
            </ul>
          )}
        </section>
      )}
    </div>
  );
}
