'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import { Coins } from 'lucide-react';
import BackLink from '@/app/components/common/BackLink';
import Select from '@/app/components/common/Select';
import { LoadError, SuccessAlert } from '@/app/components/common/Alert';
import { DataTable, type Column } from '@/app/components/ui/table/DataTable';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { formatMoney } from '@/lib/currency';
import type { InboxSources } from '../messages';
import { INBOX, minutesText } from '../inbox';
import SpendDrawer from './SpendDrawer';

type SourceRow = InboxSources['sources'][number];
type AdRow = InboxSources['ads'][number];
type PersonRow = InboxSources['team'][number];

const cell = (key: string, text: string | number, className = 'text-slate-700') => <span key={key} className={`text-sm ${className}`}>{text}</span>;

export default function InboxSourcesReport() {
  const [period, setPeriod] = useState('month');
  const [report, setReport] = useState<InboxSources | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [spending, setSpending] = useState(false);
  const turn = useRef(0);

  const load = useCallback(() => {
    const mine = ++turn.current;
    api.get<InboxSources>('/inbox/sources', { params: { period } })
      .then((res) => { if (mine === turn.current) { setReport(res.data); setError(''); } })
      .catch((err) => { if (mine === turn.current) setError(apiError(err, 'No se pudo cargar el informe.')); });
  }, [period]);

  useEffect(() => { load(); }, [load]);

  const money = (value: number | null | undefined) => (value === null || value === undefined ? '—' : formatMoney(value, report?.currency));
  const top = Math.max(1, ...(report?.sources ?? []).map((s) => s.conversations));

  const results = <T extends { conversations: number; bookings: number; booked_rate: number; attended: number; sales: number | null }>(id: (row: T) => string): Column<T>[] => [
    { header: 'Conversaciones', cell: (row) => cell(`c-${id(row)}`, row.conversations) },
    { header: 'Reservaron', cell: (row) => cell(`b-${id(row)}`, `${row.bookings}${row.conversations ? ` (${row.booked_rate} %)` : ''}`) },
    { header: 'Vinieron', cell: (row) => cell(`a-${id(row)}`, row.attended) },
    ...(report?.money ? [{ header: 'Vendido', cell: (row: T) => cell(`s-${id(row)}`, money(row.sales)) }] : []),
  ];

  const sourceColumns: Column<SourceRow>[] = [
    { header: 'Origen', cell: (row) => cell(`l-${row.source}`, row.label, 'font-semibold text-slate-900') },
    ...results<SourceRow>((row) => row.source),
    ...(report?.money ? [
      { header: 'Invertido', cell: (row: SourceRow) => cell(`i-${row.source}`, row.invested === null ? 'Sin inversión' : money(row.invested)) },
      { header: 'Costo por visita', cell: (row: SourceRow) => cell(`v-${row.source}`, money(row.cost_per_visit), 'font-semibold text-slate-900') },
    ] : []),
  ];

  const adColumns: Column<AdRow>[] = [
    { header: 'Anuncio', cell: (row) => (row.url && /^https:\/\//.test(row.url) ? <a key={`t-${row.id}`} href={row.url} target="_blank" rel="noopener noreferrer" className="text-sm font-semibold text-brand-accent underline underline-offset-2">{row.title}</a> : cell(`t-${row.id}`, row.title, 'font-semibold text-slate-900')) },
    ...results<AdRow>((row) => row.id),
  ];

  const teamColumns: Column<PersonRow>[] = [
    { header: 'Persona', cell: (row) => cell(`n-${row.id}`, row.name, 'font-semibold text-slate-900') },
    { header: 'Abiertas', cell: (row) => cell(`o-${row.id}`, row.open) },
    { header: 'Respondió', cell: (row) => cell(`r-${row.id}`, row.replies) },
    { header: 'Responde en', cell: (row) => cell(`m-${row.id}`, minutesText(row.minutes)) },
  ];

  return (
    <div className="mb-8 space-y-5" data-inbox-sources>
      <BackLink href={INBOX}>Volver a las conversaciones</BackLink>
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="min-w-0">
          <h1 className="text-2xl font-bold text-brand-ink">De dónde llegan</h1>
          <p className="text-sm text-slate-600">Qué trae más conversaciones y cuántas terminan en una visita.{report?.branch ? ` Las citas son solo de ${report.branch}.` : ''}</p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <div className="w-52"><Select ariaLabel="Periodo" clearable={false} value={period} options={report?.periods ?? [{ value: 'month', label: 'Este mes' }]} onChange={(e) => { setNotice(''); setPeriod(String(e.target.value)); }} /></div>
          {report?.can.spend && <button type="button" data-open-spend onClick={() => { setNotice(''); setSpending(true); }} className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm font-semibold text-brand-ink hover:bg-slate-50"><Coins size={15} /> Anotar lo invertido</button>}
        </div>
      </div>
      <SuccessAlert message={notice} />
      <LoadError message={error} onRetry={load} />
      {!report && !error && <p role="status" className="text-sm text-slate-500">Cargando...</p>}
      {report && (
        <>
          <div className="grid items-start gap-5 xl:grid-cols-[2fr_3fr]">
            <section className="space-y-3 rounded-2xl border border-slate-200/80 bg-white p-5" data-bars>
              <h2 className="text-base font-bold text-brand-ink">Conversaciones por origen</h2>
              <ul className="space-y-2.5">
                {report.sources.map((source) => (
                  <li key={source.source} className="grid grid-cols-[7.5rem_minmax(0,1fr)_2.5rem] items-center gap-3 text-sm text-slate-700">
                    <span>{source.label}</span>
                    <span aria-hidden="true" className="h-4"><span className="block h-4 rounded-sm bg-brand-soft" style={{ width: `${(source.conversations / top) * 100}%` }} /></span>
                    <span className="text-right font-semibold text-slate-900">{source.conversations}</span>
                  </li>
                ))}
              </ul>
            </section>
            <DataTable<PersonRow> title="Quién responde" columns={teamColumns} data={report.team} getItemKey={(row) => row.id} entityLabel="personas" />
          </div>
          <DataTable<SourceRow> title="Qué resultado da cada origen" columns={sourceColumns} data={report.sources} getItemKey={(row) => row.source} entityLabel="orígenes" />
          {report.ads.length > 0 && <DataTable<AdRow> title="Tus anuncios" columns={adColumns} data={report.ads} getItemKey={(row) => row.id || 'sin-titulo'} entityLabel="anuncios" />}
          <p className="text-sm text-slate-600">Meta dice de qué anuncio viene cada mensaje. Una cita cuenta para un origen si se reservó en los 7 días que siguen al primer mensaje.{report.can.spend ? ' Lo invertido lo escribes tú.' : ''} El tiempo de respuesta cuenta solo tu horario de atención.</p>
          <SpendDrawer isOpen={spending} report={report} onClose={() => setSpending(false)} onSaved={() => { setSpending(false); setNotice('Guardado.'); load(); }} />
        </>
      )}
    </div>
  );
}
