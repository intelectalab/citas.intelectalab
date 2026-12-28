'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import { ArrowDown, ArrowUp, Bookmark, Columns3, Download, Loader2, Mail, Trash2, Users } from 'lucide-react';
import { LoadError, SuccessAlert } from '@/app/components/common/Alert';
import DateField from '@/app/components/common/DateField';
import Floating from '@/app/components/common/Floating';
import { Pager } from '@/app/components/common/Pager';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { downloadBlob } from '@/app/components/ui/table/exportTable';
import { apiError, formatDate, todayISO } from '@/features/appointments/appointments';
import { changeOf, formatMetric } from '@/features/reports/builder';
import { BuilderChart } from '@/features/reports/components/BuilderChart';
import { cardClass } from '@/features/reports/components/ReportParts';
import { useLoad } from '@/hooks/useLoad';
import { api } from '@/lib/axios';
import { ConsoleReportPayments, SaveConsoleReport, ScheduleConsoleReport } from './ConsoleReportPanels';
import { FILTERS, isReady, presetQuery, sameQuery, savedQuery, toBody, type FilterKey, type Group, type Metric, type Options, type Query, type Result, type ResultRow, type Saved, type SavedList } from './consoleQuery';

const TONES = { good: 'text-emerald-700', bad: 'text-rose-700', same: 'text-slate-500' };
const quiet = 'inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-lg border border-slate-300 bg-white text-sm font-semibold text-brand-ink hover:bg-slate-50 transition-colors disabled:opacity-50 cursor-pointer';

function Builder({ options }: { options: Options }) {
  const [query, setQuery] = useState<Query>(() => presetQuery(options.presets[0]));
  const [result, setResult] = useState<Result | null>(null);
  const [settled, setSettled] = useState('');
  const [attempt, setAttempt] = useState(0);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [saved, setSaved] = useState<Saved[]>([]);
  const [savedId, setSavedId] = useState('');
  const [panel, setPanel] = useState<'' | 'save' | 'schedule'>('');
  const [scheduleNext, setScheduleNext] = useState(false);
  const [row, setRow] = useState<ResultRow | null>(null);
  const [columns, setColumns] = useState(false);
  const [removing, setRemoving] = useState<Saved | null>(null);
  const [busy, setBusy] = useState('');
  const columnsRef = useRef<HTMLButtonElement>(null);
  const closeColumns = useCallback(() => setColumns(false), []);

  const waiting = !isReady(query);
  const body = JSON.stringify(toBody(query));
  const turn = `${body}#${attempt}`;
  const loading = !waiting && settled !== turn;

  useEffect(() => {
    if (waiting) return;
    let alive = true;
    api.post<Result>('/admin/reports/query', JSON.parse(body))
      .then((res) => { if (alive) { setResult(res.data); setError(''); } })
      .catch((err) => { if (alive) setError(apiError(err, 'No se pudo cargar el reporte.')); })
      .finally(() => { if (alive) setSettled(turn); });
    return () => { alive = false; };
  }, [body, turn, waiting]);

  useEffect(() => {
    api.get<SavedList>('/admin/reports/saved').then((res) => setSaved(res.data.items)).catch((err) => setError(apiError(err, 'No se pudieron cargar tus reportes guardados.')));
  }, []);

  const change = (next: Partial<Query>) => { setNotice(''); setQuery({ ...query, page: 1, ...next }); };
  const open = (next: Query, id = '') => { setNotice(''); setSavedId(id); setQuery(next); };
  const filter = (key: FilterKey, value: string) => {
    const filters = { ...query.filters };
    if (value) filters[key] = value;
    else delete filters[key];
    change({ filters });
  };
  const toggle = (key: Metric) => {
    const metrics = options.metrics.map((item) => item.key).filter((item) => (item === key ? !query.metrics.includes(key) : query.metrics.includes(item)));
    if (metrics.length === 0) return;
    change({ metrics, metric: metrics.includes(query.metric) ? query.metric : metrics[0], sort: query.sort === 'label' || metrics.includes(query.sort as Metric) ? query.sort : null });
  };
  const sortBy = (key: string) => change(query.sort === key ? { desc: !query.desc } : { sort: key, desc: key !== 'label' });

  const active = saved.find((item) => item.id === savedId) ?? null;
  const preset = active ? undefined : options.presets.find((item) => item.group === query.group && item.metrics.length === query.metrics.length && item.metrics.every((metric) => query.metrics.includes(metric)));
  const group = options.groups.find((item) => item.value === result?.query.group);
  const drawn = options.metrics.find((item) => item.key === (result?.query.metric ?? result?.query.metrics[0]));
  const shown = options.metrics.filter((item) => result?.query.metrics.includes(item.key));
  const title = active?.name ?? preset?.label ?? `${options.metrics.find((item) => item.key === query.metric)?.label ?? ''} ${options.groups.find((item) => item.value === query.group)?.label.toLowerCase() ?? ''}`;
  const changed = active ? !sameQuery(savedQuery(active.definition), query) : false;
  const pages = result ? Math.max(1, Math.ceil(result.count / result.per_page)) : 1;

  const keep = (item: Saved) => {
    setSaved((items) => [...items.filter((one) => one.id !== item.id), item].sort((a, b) => a.name.localeCompare(b.name)));
    setSavedId(item.id);
  };

  const download = async () => {
    try {
      setBusy('download');
      setError('');
      const res = await api.post('/admin/reports/query/export', { query: toBody(query), name: title }, { responseType: 'blob' });
      downloadBlob(res.data as Blob, `${title.toLowerCase().replace(/\s+/g, '-')}-${todayISO()}.xlsx`);
    } catch (err) {
      setError(apiError(err, 'No se pudo descargar el reporte.'));
    } finally {
      setBusy('');
    }
  };

  const remove = async () => {
    if (!removing) return;
    try {
      setBusy('remove');
      await api.delete(`/admin/reports/saved/${removing.id}`);
      setSaved((items) => items.filter((item) => item.id !== removing.id));
      if (savedId === removing.id) setSavedId('');
      setNotice('Se borró el reporte guardado.');
    } catch (err) {
      setError(apiError(err, 'No se pudo borrar el reporte.'));
    } finally {
      setRemoving(null);
      setBusy('');
    }
  };

  const schedule = () => {
    if (active?.mine && !changed) setPanel('schedule');
    else { setScheduleNext(true); setPanel('save'); }
  };

  const itemClass = (on: boolean) => `shrink-0 lg:w-full text-left whitespace-nowrap lg:whitespace-normal rounded-lg px-3 py-2 text-sm transition-colors cursor-pointer ${on ? 'bg-brand text-white font-semibold' : 'text-slate-700 hover:bg-slate-50'}`;
  const ariaSort = (key: string) => (query.sort === key ? (query.desc ? 'descending' as const : 'ascending' as const) : undefined);
  const sorter = (key: string, label: string, hint?: string) => (
    <button type="button" data-sort={key} title={hint} onClick={() => sortBy(key)} className="inline-flex items-center gap-1 font-bold hover:text-brand-ink cursor-pointer">
      {label}{query.sort === key && (query.desc ? <ArrowDown size={12} aria-hidden="true" /> : <ArrowUp size={12} aria-hidden="true" />)}
    </button>
  );

  return (
    <div className="space-y-4" data-console-builder>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="text-sm text-slate-600">Elige uno listo o arma el tuyo. Los ingresos son los mismos del resumen.</p>
        <div className="flex flex-wrap gap-2">
          <button type="button" data-save-open disabled={waiting} onClick={() => { setScheduleNext(false); setPanel('save'); }} className={quiet}><Bookmark size={15} /> Guardar</button>
          <button type="button" data-schedule-open disabled={waiting || query.period === 'custom'} title={query.period === 'custom' ? 'Un reporte con fechas fijas no se puede enviar por correo' : undefined} onClick={schedule} className={quiet}><Mail size={15} /> Enviar por correo</button>
          <button type="button" data-download-report disabled={waiting || busy === 'download'} onClick={download} className="inline-flex items-center justify-center gap-1.5 px-3.5 py-2 rounded-lg bg-brand text-white text-sm font-semibold hover:bg-brand-hover disabled:opacity-50 cursor-pointer">{busy === 'download' ? <Loader2 size={15} className="animate-spin" /> : <Download size={15} />} Descargar Excel</button>
        </div>
      </div>

      <SuccessAlert message={notice} />

      <div className="grid gap-4 lg:grid-cols-[13rem_minmax(0,1fr)] items-start">
        <nav aria-label="Reportes" className={`${cardClass} p-2 lg:p-3 min-w-0`}>
          <div className="flex lg:block gap-1 overflow-x-auto lg:overflow-visible lg:space-y-0.5">
            <p className="hidden lg:block px-3 pt-1 pb-2 text-sm font-bold text-brand-ink">Listos</p>
            {options.presets.map((item) => <button key={item.key} type="button" data-preset={item.key} aria-current={preset?.key === item.key || undefined} onClick={() => open(presetQuery(item))} className={itemClass(preset?.key === item.key)}>{item.label}</button>)}
            {saved.length > 0 && <p className="hidden lg:block px-3 pt-4 pb-2 text-sm font-bold text-brand-ink">Guardados</p>}
            {saved.map((item) => (
              <div key={item.id} className="flex shrink-0 items-center gap-0.5" data-saved={item.id}>
                <button type="button" aria-current={savedId === item.id || undefined} title={item.by ? `Lo compartió ${item.by}` : undefined} onClick={() => open(savedQuery(item.definition), item.id)} className={`${itemClass(savedId === item.id)} lg:flex-1 min-w-0`}>
                  {item.name}
                  {item.shared && <Users size={12} className="inline ml-1.5 -mt-0.5" aria-label="Compartido" />}
                  {item.schedule && <Mail size={12} className="inline ml-1.5 -mt-0.5" aria-label="Se envía por correo" />}
                </button>
                {item.mine && <button type="button" aria-label={`Borrar ${item.name}`} onClick={() => setRemoving(item)} className="p-2 rounded-lg text-slate-500 hover:text-rose-700 hover:bg-rose-50 cursor-pointer"><Trash2 size={14} /></button>}
              </div>
            ))}
          </div>
        </nav>

        <div className="space-y-4 min-w-0">
          <div className="grid grid-cols-2 xl:grid-cols-5 gap-2" data-builder-filters>
            <Select ariaLabel="Periodo" clearable={false} value={query.period} onChange={(event) => change({ period: String(event.target.value) })} options={options.periods} />
            {query.period === 'custom' && (
              <>
                <DateField ariaLabel="Desde" placeholder="Desde" value={query.from ?? ''} max={query.to ?? todayISO()} onChange={(value) => change({ from: value || null })} />
                <DateField ariaLabel="Hasta" placeholder="Hasta" value={query.to ?? ''} min={query.from ?? undefined} max={todayISO()} onChange={(value) => change({ to: value || null })} />
              </>
            )}
            {FILTERS.map(({ key, name, all }) => <Select key={key} ariaLabel={name} placeholder={all} value={query.filters[key] ?? ''} onChange={(event) => filter(key, String(event.target.value))} options={options.filters[key]} />)}
          </div>
          <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
            <span className="flex items-center gap-2 text-sm text-slate-600"><Switch checked={query.compare} onChange={(compare) => change({ compare, page: query.page })} label="Comparar con el periodo anterior" /> Comparar con el periodo anterior</span>
            {Object.keys(query.filters).length > 0 && <button type="button" data-clear-filters onClick={() => change({ filters: {} })} className="text-sm font-semibold text-brand-accent hover:text-brand-ink cursor-pointer">Quitar filtros</button>}
          </div>

          {error && <LoadError message={error} onRetry={() => setAttempt((value) => value + 1)} />}
          {waiting && <p className="text-sm text-slate-500">Elige desde y hasta qué día.</p>}
          {loading && !result && <p className="text-sm text-slate-500">Cargando el reporte...</p>}

          {result && drawn && group && (
            <div className={`space-y-4 transition-opacity ${loading || waiting ? 'opacity-60' : ''}`} aria-busy={loading}>
              <div className="grid grid-cols-2 xl:grid-cols-4 gap-3">
                {shown.slice(0, 4).map((item) => {
                  const absent = result.missing[item.key];
                  const diff = result.previous && !absent && item.key !== 'unpaid' ? changeOf(item, result.totals[item.key], result.previous[item.key]) : null;
                  return (
                    <button key={item.key} type="button" data-figure={item.key} aria-pressed={query.metric === item.key} title={item.hint} onClick={() => change({ metric: item.key, page: query.page })} className={`text-left bg-white rounded-2xl border-2 px-4 py-3 transition-colors cursor-pointer ${query.metric === item.key ? 'border-brand' : 'border-slate-200 hover:border-slate-300'}`}>
                      <span className="block text-xs font-semibold text-slate-500">{item.label}</span>
                      <span className="block mt-0.5 text-lg sm:text-xl font-bold text-brand-ink tabular-nums break-words" data-figure-value>{absent ? 'No aplica' : formatMetric(item, result.totals[item.key], result.currency)}</span>
                      {absent ? <span className="block mt-0.5 text-xs text-slate-500">{absent}</span> : diff && <span className={`block mt-0.5 text-xs font-semibold ${TONES[diff.tone]}`} data-figure-change={diff.tone}>{diff.text}</span>}
                    </button>
                  );
                })}
              </div>

              <section className={cardClass}>
                <div className="px-5 sm:px-6 pt-5 pb-4 flex flex-wrap items-center justify-between gap-3">
                  <div>
                    <h2 className="text-base font-bold text-brand-ink" data-builder-title>{title}{changed ? ' (con cambios)' : ''}</h2>
                    <p className="text-xs text-slate-500 mt-0.5">{drawn.label} · del {formatDate(result.range.from, { day: 'numeric', month: 'long', year: 'numeric' })} al {formatDate(result.range.to, { day: 'numeric', month: 'long', year: 'numeric' })}</p>
                  </div>
                  <div className="w-48"><Select ariaLabel="Agrupar por" clearable={false} value={query.group} onChange={(event) => change({ group: event.target.value as Group, sort: null })} options={options.groups} /></div>
                </div>
                {result.missing[drawn.key]
                  ? <p className="px-6 pb-6 text-sm text-slate-500">{result.missing[drawn.key]}</p>
                  : <BuilderChart key={`${group.value}-${drawn.key}-${result.range.from}`} points={result.chart} group="month" time={group.time} metric={drawn} currency={result.currency} />}
              </section>

              <section className={cardClass}>
                <div className="px-5 sm:px-6 pt-5 pb-3 flex items-center justify-between gap-3">
                  <h2 className="text-base font-bold text-brand-ink">Detalle</h2>
                  <button ref={columnsRef} type="button" data-columns-open aria-expanded={columns} onClick={() => setColumns(!columns)} className={quiet}><Columns3 size={15} /> Columnas</button>
                  <Floating anchorRef={columnsRef} open={columns} onClose={closeColumns} align="right" role="group" ariaLabel="Columnas" className="w-64 overflow-y-auto rounded-xl border border-slate-200 bg-white p-2 shadow-lg">
                    {options.metrics.map((item) => (
                      <label key={item.key} className="flex items-center gap-2 rounded-lg px-2 py-1.5 text-sm text-slate-700 hover:bg-slate-50 cursor-pointer">
                        <input type="checkbox" data-column={item.key} checked={query.metrics.includes(item.key)} disabled={query.metrics.length === 1 && query.metrics.includes(item.key)} onChange={() => toggle(item.key)} className="rounded border-slate-300 accent-brand cursor-pointer" /> {item.label}
                      </label>
                    ))}
                  </Floating>
                </div>
                {result.rows.length === 0 ? <p className="px-5 sm:px-6 pb-6 text-sm text-slate-500">No hay datos con estos filtros. Prueba con otro periodo.</p> : (
                  <>
                    <div className="overflow-x-auto">
                      <table className="w-full text-sm" data-builder-table>
                        <thead>
                          <tr className="text-xs text-slate-500 border-b border-slate-200">
                            <th aria-sort={ariaSort('label')} className="px-5 sm:px-6 py-2.5 text-left">{sorter('label', group.title)}</th>
                            {shown.map((item) => <th key={item.key} aria-sort={ariaSort(item.key)} className="px-4 py-2.5 text-right whitespace-nowrap">{sorter(item.key, item.label, item.hint)}</th>)}
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                          {result.rows.map((item) => (
                            <tr key={item.key} data-builder-row={item.key} className="hover:bg-slate-50">
                              <td className="px-5 sm:px-6 py-3 min-w-44"><button type="button" onClick={() => setRow(item)} className="text-left font-semibold text-brand-accent underline underline-offset-2 hover:text-brand-ink cursor-pointer">{item.label}</button></td>
                              {shown.map((column) => <td key={column.key} className="px-4 py-3 text-right tabular-nums whitespace-nowrap text-slate-700">{result.missing[column.key] ? 'No aplica' : formatMetric(column, item.values[column.key], result.currency)}</td>)}
                            </tr>
                          ))}
                        </tbody>
                        <tfoot>
                          <tr className="border-t-2 border-slate-200 font-bold text-slate-900" data-builder-total>
                            <td className="px-5 sm:px-6 py-3">Total</td>
                            {shown.map((column) => <td key={column.key} className="px-4 py-3 text-right tabular-nums whitespace-nowrap">{result.missing[column.key] ? 'No aplica' : formatMetric(column, result.totals[column.key], result.currency)}</td>)}
                          </tr>
                        </tfoot>
                      </table>
                    </div>
                    <div className="px-5 sm:px-6 py-4 border-t border-slate-100 flex flex-wrap items-center justify-between gap-3">
                      <p className="text-xs text-slate-500">Toca un nombre para ver los pagos que lo forman.{shown.some((item) => item.key === 'tenants') && group.value !== 'tenant' ? ' En «Empresas», el total cuenta a cada una una sola vez: puede no ser la suma de las filas.' : ''}</p>
                      {pages > 1 && <Pager page={result.page} pages={pages} onChange={(page) => change({ page })} />}
                    </div>
                  </>
                )}
              </section>
            </div>
          )}
        </div>
      </div>

      {panel === 'save' && <SaveConsoleReport query={query} current={active} suggestion={title} onClose={() => { setPanel(''); setScheduleNext(false); }} onSaved={(item) => { keep(item); setNotice('Se guardó el reporte.'); setPanel(scheduleNext ? 'schedule' : ''); setScheduleNext(false); }} />}
      {panel === 'schedule' && active && <ScheduleConsoleReport report={active} onClose={() => setPanel('')} onSaved={(item, text) => { keep(item); setNotice(text); setPanel(''); }} />}
      {row && result && <ConsoleReportPayments row={row} query={savedQuery(result.query)} currency={result.currency} onClose={() => setRow(null)} />}
      <AppModal isOpen={removing !== null} variant="danger" title="¿Borrar este reporte guardado?" message={`«${removing?.name ?? ''}» desaparece de la lista${removing?.schedule ? ' y deja de enviarse por correo' : ''}. Los datos no se borran.`} confirmText="Borrar" onConfirm={() => void remove()} onClose={() => setRemoving(null)} isLoading={busy === 'remove'} />
    </div>
  );
}

export default function ConsoleReportBuilder() {
  const { data, error, reload } = useLoad(() => api.get<Options>('/admin/reports/options').then((res) => res.data), [], (err) => apiError(err, 'No se pudieron cargar los reportes.'));
  if (error) return <LoadError message={error} onRetry={reload} />;
  return data ? <Builder options={data} /> : <p className="text-sm text-slate-500">Cargando los reportes...</p>;
}
