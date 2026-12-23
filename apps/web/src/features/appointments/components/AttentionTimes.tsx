'use client';

import { ErrorAlert } from '@/app/components/common/Alert';
import { useEffect, useState } from 'react';
import { CalendarCheck, Clock, Hourglass, Scale, Timer } from 'lucide-react';
import { api } from '@/lib/axios';
import { suggestPlural, useVocabulary } from '@/hooks/useVocabulary';
import { addDays, apiError, formatDate, formatMinutes, timeOf, todayISO } from '../appointments';
import Select from '@/app/components/common/Select';
import DateField from '@/app/components/common/DateField';
import { CustomerLink, ProfessionalLink } from '@/app/components/common/PersonLink';
import ExportMenu from '@/app/components/ui/table/ExportMenu';
import type { ExportColumn } from '@/app/components/ui/table/exportTable';

import type { AgendaSchemas } from '@/types/panel';
type TimingRow = AgendaSchemas['TimingRow'];

type MetricsPayload = AgendaSchemas['AttentionMetrics'];
type DetailRow = AgendaSchemas['TimingDetailRow'];

const PERIODS: { id: string; label: string; days: number }[] = [
  { id: '7', label: 'Últimos 7 días', days: 7 },
  { id: '30', label: 'Últimos 30 días', days: 30 },
  { id: '90', label: 'Últimos 90 días', days: 90 },
  { id: 'custom', label: 'Elegir fechas', days: 0 },
];

const detailColumns: ExportColumn<DetailRow>[] = [
  { header: 'Fecha', value: (row) => row.starts_at.replace('T', ' ') },
  { header: 'Código', value: (row) => row.code },
  { header: 'Cliente', value: (row) => row.customer?.name ?? '' },
  { header: 'Atendió', value: (row) => row.professional?.name ?? '' },
  { header: 'Servicio', value: (row) => row.service ?? '' },
  { header: 'Sede', value: (row) => row.branch ?? '' },
  { header: 'Duró (min)', type: 'number', value: (row) => (row.actual_minutes === null ? null : Math.round(row.actual_minutes)) },
  { header: 'Asignado (min)', type: 'number', value: (row) => (row.planned_minutes === null ? null : Math.round(row.planned_minutes)) },
  { header: 'Diferencia (min)', type: 'number', value: (row) => (row.diff_minutes === null ? null : Math.round(row.diff_minutes)) },
  { header: 'Espera (min)', type: 'number', value: (row) => (row.wait_minutes === null ? null : Math.round(row.wait_minutes)) },
];

function DetailTable({ title, rows, period }: { title: string; rows: DetailRow[]; period: string }) {
  const vocab = useVocabulary();
  return (
    <section className={`${cardClass} overflow-hidden`} data-table="detail">
      <div className="px-6 pt-5 pb-3 flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 className="text-sm font-extrabold text-brand-ink uppercase tracking-wider">{title}</h2>
          <p className="text-xs text-slate-500 font-medium mt-1">Cada atención del periodo, de la más reciente a la más antigua.</p>
        </div>
        {rows.length > 0 && (
          <ExportMenu title={`Tiempos de atención · ${title}`} screen="attention-detail" columns={detailColumns} filtered={rows} selected={[]} filters={[period]} />
        )}
      </div>
      {rows.length === 0 ? (
        <p className="px-6 pb-6 text-sm text-slate-500">Aún no hay atenciones en este periodo.</p>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-[11px] font-bold text-slate-500 uppercase tracking-wider border-y border-slate-100 bg-slate-50">
                <th className="px-6 py-2.5">Fecha</th>
                <th className="px-4 py-2.5">{vocab.client}</th>
                <th className="px-4 py-2.5">{vocab.pro}</th>
                <th className="px-4 py-2.5">Servicio</th>
                <th className="px-4 py-2.5 text-right">Duró</th>
                <th className="px-4 py-2.5 text-right">Asignado</th>
                <th className="px-4 py-2.5">Frente a lo asignado</th>
                <th className="px-4 py-2.5 text-right">Espera</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {rows.map((row) => (
                <tr key={row.id} data-detail-row={row.code}>
                  <td className="px-6 py-3 text-slate-700 whitespace-nowrap">{formatDate(row.starts_at.slice(0, 10), { day: 'numeric', month: 'short' })} · {timeOf(row.starts_at)}</td>
                  <td className="px-4 py-3 font-semibold text-slate-800">{row.customer ? <CustomerLink id={row.customer.id}>{row.customer.name}</CustomerLink> : '—'}</td>
                  <td className="px-4 py-3 text-slate-700">{row.professional ? <ProfessionalLink id={row.professional.id}>{row.professional.name}</ProfessionalLink> : '—'}</td>
                  <td className="px-4 py-3 text-slate-700">{row.service ?? '—'}{row.branch && <span className="block text-[11px] text-slate-500">{row.branch}</span>}</td>
                  <td className="px-4 py-3 text-right tabular-nums text-slate-800">{row.measured ? formatMinutes(row.actual_minutes) : <span className="text-slate-500">Sin medir</span>}</td>
                  <td className="px-4 py-3 text-right tabular-nums text-slate-600">{formatMinutes(row.planned_minutes)}</td>
                  <td className="px-4 py-3"><Diff minutes={row.diff_minutes} /></td>
                  <td className="px-4 py-3 text-right tabular-nums text-slate-600">{formatMinutes(row.wait_minutes)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  );
}

const cardClass = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs';

function Diff({ minutes }: { minutes: number | null }) {
  if (minutes === null) return <span className="text-slate-500">—</span>;
  if (Math.round(minutes) === 0) return <span className="text-slate-500">En su tiempo</span>;

  return (
    <span className={`font-semibold ${minutes > 0 ? 'text-rose-700' : 'text-emerald-700'}`}>
      {formatMinutes(minutes)} {minutes > 0 ? 'más' : 'menos'}
    </span>
  );
}

const exportColumns = (firstColumn: string, showTotal: boolean): ExportColumn<TimingRow>[] => [
  { header: firstColumn, value: (row) => row.name },
  { header: 'Atenciones', type: 'number', value: (row) => row.completed },
  { header: 'Con tiempo medido', type: 'number', value: (row) => row.measured },
  { header: 'Tiempo promedio (min)', type: 'number', value: (row) => (row.avg_minutes === null ? null : Math.round(row.avg_minutes)) },
  { header: 'Asignado (min)', type: 'number', value: (row) => (row.planned_minutes === null ? null : Math.round(row.planned_minutes)) },
  { header: 'Diferencia frente a lo asignado (min)', type: 'number', value: (row) => (row.diff_minutes === null ? null : Math.round(row.diff_minutes)) },
  showTotal
    ? { header: 'Tiempo total (min)', type: 'number', value: (row) => (row.total_minutes === null ? null : Math.round(row.total_minutes)) }
    : { header: 'Espera promedio (min)', type: 'number', value: (row) => (row.avg_wait_minutes === null ? null : Math.round(row.avg_wait_minutes)) },
];

function TimingTable({ title, hint, firstColumn, rows, tableKey, showTotal = false, period }: {
  period: string;
  title: string;
  hint: string;
  firstColumn: string;
  rows: TimingRow[];
  tableKey: string;
  showTotal?: boolean;
}) {
  const ranked = rows.filter((row) => row.relative_minutes != null);
  const best = ranked.length > 1 ? ranked.reduce((a, b) => ((a.relative_minutes as number) <= (b.relative_minutes as number) ? a : b)) : null;
  const longest = Math.max(1, ...rows.map((row) => row.avg_minutes ?? 0));

  return (
    <section className={`${cardClass} overflow-hidden`} data-table={tableKey}>
      <div className="px-6 pt-5 pb-3 flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 className="text-sm font-extrabold text-brand-ink uppercase tracking-wider">{title}</h2>
          <p className="text-xs text-slate-500 font-medium mt-1">{hint}</p>
        </div>
        {rows.length > 0 && (
          <ExportMenu title={`Tiempos de atención ${title.toLowerCase()}`} screen={`attention-${tableKey}`} columns={exportColumns(firstColumn, showTotal)} filtered={rows} selected={[]} filters={[period]} />
        )}
      </div>

      {rows.length === 0 ? (
        <p className="px-6 pb-6 text-sm text-slate-500">Aún no hay atenciones en este periodo.</p>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-[11px] font-bold text-slate-500 uppercase tracking-wider border-y border-slate-100 bg-slate-50">
                <th className="px-6 py-2.5">{firstColumn}</th>
                <th className="px-4 py-2.5 text-right">Atenciones</th>
                <th className="px-4 py-2.5">Tiempo promedio</th>
                <th className="px-4 py-2.5 text-right">Asignado</th>
                <th className="px-4 py-2.5">Frente a lo asignado</th>
                <th className="px-4 py-2.5 text-right">{showTotal ? 'Tiempo total' : 'Espera promedio'}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {rows.map((row) => (
                <tr key={row.id} data-row={row.name}>
                  <td className="px-6 py-3 font-semibold text-slate-800">
                    {tableKey === 'professional'
                      ? <ProfessionalLink id={row.id}>{row.name}</ProfessionalLink>
                      : tableKey === 'customer'
                        ? <CustomerLink id={row.id}>{row.name}</CustomerLink>
                        : row.name}
                    {best?.id === row.id && tableKey === 'professional' && (
                      <span className="ml-2 px-2 py-0.5 text-[11px] font-semibold bg-emerald-50 text-emerald-700 rounded-full" title="Compara cada atención con lo que dura ese mismo servicio con todo el equipo. Solo cuenta a quien tiene al menos 5 atenciones medidas.">Más ágil</span>
                    )}
                  </td>
                  <td className="px-4 py-3 text-right text-slate-700 tabular-nums">
                    {row.completed}
                    {row.measured < row.completed && (
                      <span className="block text-[11px] text-slate-500">{row.measured} {row.measured === 1 ? 'medida' : 'medidas'}</span>
                    )}
                  </td>
                  <td className="px-4 py-3">
                    {row.avg_minutes === null ? (
                      <span className="text-slate-500">Sin medir</span>
                    ) : (
                      <div className="flex items-center gap-3">
                        <span className="w-20 shrink-0 font-semibold text-slate-800 tabular-nums">{formatMinutes(row.avg_minutes)}</span>
                        <span className="flex-1 h-1.5 min-w-16 rounded-full bg-slate-100 overflow-hidden">
                          <span className="block h-full rounded-full bg-[var(--accent)]" style={{ width: `${Math.max(4, (row.avg_minutes / longest) * 100)}%` }} />
                        </span>
                      </div>
                    )}
                  </td>
                  <td className="px-4 py-3 text-right text-slate-600 tabular-nums">{formatMinutes(row.planned_minutes)}</td>
                  <td className="px-4 py-3"><Diff minutes={row.diff_minutes} /></td>
                  <td className="px-4 py-3 text-right text-slate-600 tabular-nums">
                    {formatMinutes(showTotal ? row.total_minutes : row.avg_wait_minutes)}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  );
}

export default function AttentionTimes() {
  const vocab = useVocabulary();
  const [period, setPeriod] = useState('30');
  const [customFrom, setCustomFrom] = useState(addDays(todayISO(), -29));
  const [customTo, setCustomTo] = useState(todayISO());
  const [branchId, setBranchId] = useState('');
  const [professionalId, setProfessionalId] = useState('');
  const [serviceId, setServiceId] = useState('');
  const [data, setData] = useState<MetricsPayload | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  useEffect(() => {
    const days = PERIODS.find((p) => p.id === period)!.days;
    const custom = period === 'custom';
    const to = custom ? customTo : todayISO();
    const from = custom ? customFrom : addDays(to, -(days - 1));
    if (!from || !to || from > to) return;

    setLoading(true);
    api.get<AgendaSchemas['AttentionMetrics']>('/appointments/metrics', { params: { from, to, branch_id: branchId || undefined, professional_id: professionalId || undefined, service_id: serviceId || undefined } })
      .then((res) => { setData(res.data); setError(''); })
      .catch((err) => setError(apiError(err, 'No se pudieron cargar los tiempos de atención.')))
      .finally(() => setLoading(false));
  }, [period, customFrom, customTo, branchId, professionalId, serviceId]);

  const options = data?.options;
  const periodLabel = period === 'custom' && data ? `Del ${data.from} al ${data.to}` : PERIODS.find((p) => p.id === period)?.label ?? '';
  const filterLabels = [
    periodLabel,
    options?.branches.find((b) => b.id === branchId)?.name,
    options?.professionals.find((p) => p.id === professionalId)?.name,
    options?.services.find((s) => s.id === serviceId)?.name,
  ].filter(Boolean).join(' · ');
  const detailTitle = [options?.professionals.find((p) => p.id === professionalId)?.name, options?.services.find((s) => s.id === serviceId)?.name].filter(Boolean).join(' · ');

  const summary = data?.summary;
  const unmeasured = summary ? summary.completed - summary.measured : 0;

  const cards: { id: string; title: string; value: string; note: string; icon: React.ReactNode; color: string }[] = summary ? [
    { id: 'completed', title: 'Atenciones', value: String(summary.completed), note: `${summary.measured} con tiempo medido`, icon: <CalendarCheck size={18} />, color: 'text-slate-500' },
    { id: 'avg', title: 'Tiempo promedio', value: formatMinutes(summary.avg_minutes), note: 'Lo que dura la atención', icon: <Timer size={18} />, color: 'text-teal-600' },
    { id: 'planned', title: 'Tiempo asignado', value: formatMinutes(summary.planned_minutes), note: 'Lo que se reservó en promedio', icon: <Clock size={18} />, color: 'text-sky-600' },
    {
      id: 'diff',
      title: 'Frente a lo asignado',
      value: summary.diff_minutes === null ? '—' : Math.round(summary.diff_minutes) === 0 ? 'En su tiempo' : `${formatMinutes(summary.diff_minutes)} ${summary.diff_minutes > 0 ? 'más' : 'menos'}`,
      note: summary.diff_minutes === null ? 'Sin atenciones medidas' : summary.diff_minutes > 0 ? 'Las atenciones se alargan' : 'Las atenciones terminan antes',
      icon: <Scale size={18} />,
      color: (summary.diff_minutes ?? 0) > 0 ? 'text-rose-700' : 'text-emerald-600',
    },
    { id: 'wait', title: 'Espera promedio', value: formatMinutes(summary.avg_wait_minutes), note: 'Desde que llega hasta que lo atienden', icon: <Hourglass size={18} />, color: 'text-violet-600' },
  ] : [];

  return (
    <div className="space-y-5 pb-8 font-sans">
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="text-2xl font-black text-brand-ink tracking-tight">Tiempos de atención</h1>
          <p className="text-sm text-slate-500 font-medium">
            {data ? `Del ${formatDate(data.from, { day: 'numeric', month: 'long' })} al ${formatDate(data.to, { day: 'numeric', month: 'long', year: 'numeric' })}` : 'Cuánto duran de verdad las atenciones'}
          </p>
        </div>

        <div className="flex items-center gap-1 p-1 bg-white border border-slate-200 rounded-xl">
          {PERIODS.map((item) => (
            <button
              key={item.id}
              type="button"
              data-period={item.id}
              aria-pressed={period === item.id}
              onClick={() => setPeriod(item.id)}
              className={`px-3 py-1.5 text-sm font-semibold rounded-lg transition-colors ${
                period === item.id ? 'bg-brand text-white' : 'text-slate-600 hover:bg-slate-50'
              }`}
            >
              {item.label}
            </button>
          ))}
        </div>
      </div>

      <div className="flex flex-wrap items-center gap-2" data-attention-filters>
        {period === 'custom' && (
          <>
            <DateField ariaLabel="Desde" size="compact" clearable={false} className="w-40" value={customFrom} max={customTo} onChange={(value) => value && setCustomFrom(value)} />
            <span className="text-sm text-slate-500">al</span>
            <DateField ariaLabel="Hasta" size="compact" clearable={false} className="w-40" value={customTo} min={customFrom} onChange={(value) => value && setCustomTo(value)} />
          </>
        )}
        {(options?.branches.length ?? 0) > 1 && (
          <div className="w-52" data-attention-branch>
            <Select ariaLabel="Sede" placeholder="Todas las sedes" value={branchId} onChange={(e) => setBranchId(String(e.target.value))} options={(options?.branches ?? []).map((b) => ({ value: b.id, label: b.name }))} />
          </div>
        )}
        {(options?.professionals.length ?? 0) > 1 && (
          <div className="w-56" data-attention-professional>
            <Select ariaLabel={vocab.pro} placeholder={`${vocab.pick('pro', 'Todos los', 'Todas las')} ${suggestPlural(vocab.pro).toLowerCase()}`} value={professionalId} onChange={(e) => setProfessionalId(String(e.target.value))} options={(options?.professionals ?? []).map((p) => ({ value: p.id, label: p.name }))} />
          </div>
        )}
        <div className="w-56" data-attention-service>
          <Select ariaLabel="Servicio" placeholder="Todos los servicios" value={serviceId} onChange={(e) => setServiceId(String(e.target.value))} options={(options?.services ?? []).map((s) => ({ value: s.id, label: s.name }))} />
        </div>
      </div>

      <ErrorAlert message={error} />

      {loading && !data ? (
        <p className="text-sm text-slate-500">Cargando tiempos...</p>
      ) : data && (
        <>
          <div className="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-5 gap-4">
            {cards.map((card) => (
              <div key={card.id} data-metric={card.id} className="bg-white px-4 py-3 rounded-2xl border border-slate-100 shadow-[0_4px_20px_-4px_rgba(0,0,0,0.05)]">
                <div className="flex items-start justify-between gap-2">
                  <div>
                    <span className="text-[10px] font-semibold tracking-wider text-slate-500 uppercase">{card.title}</span>
                    <div className="mt-0.5 text-2xl font-extrabold tracking-tight text-slate-900">{card.value}</div>
                    <span className="block text-xs text-slate-500 mt-0.5">{card.note}</span>
                  </div>
                  <div className={`p-2 rounded-xl bg-slate-50 border border-slate-100 ${card.color}`}>{card.icon}</div>
                </div>
              </div>
            ))}
          </div>

          {detailTitle && <DetailTable title={detailTitle} rows={data.detail} period={filterLabels} />}

          {unmeasured > 0 && (
            <p className="text-xs text-slate-600 bg-slate-100 border border-slate-200/70 rounded-xl px-4 py-3" data-unmeasured>
              {unmeasured} {unmeasured === 1 ? 'atención no entra' : 'atenciones no entran'} en los promedios: no se marcó «Iniciar atención» y «Dar por atendida» en su momento,
              o la cita quedó abierta mucho más de lo asignado. Para medir bien, marca cada paso cuando ocurre.
            </p>
          )}

          <TimingTable
            period={filterLabels}
            tableKey="professional"
            title={`Por ${vocab.pro.toLowerCase()}`}
            hint="Cuánto tarda cada quien frente al tiempo que tenía asignado. «Más ágil» compara cada atención con lo que dura ese mismo servicio con el resto del equipo, y solo cuenta a quien tiene al menos 5 atenciones medidas."
            firstColumn={vocab.pro}
            rows={data.by_professional}
          />

          <TimingTable
            period={filterLabels}
            tableKey="service"
            title="Por servicio"
            hint="Si un servicio siempre dura más o menos de lo asignado, conviene ajustar su duración en Servicios."
            firstColumn="Servicio"
            rows={data.by_service}
          />

          <TimingTable
            period={filterLabels}
            tableKey="customer"
            title={`Por ${vocab.client.toLowerCase()}`}
            hint={`Cuánto tiempo ha ocupado cada ${vocab.client.toLowerCase()} en sus atenciones del periodo.`}
            firstColumn={vocab.client}
            rows={data.by_customer}
            showTotal
          />
        </>
      )}
    </div>
  );
}
