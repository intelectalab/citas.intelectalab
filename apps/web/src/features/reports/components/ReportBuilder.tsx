'use client';

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ArrowDown, ArrowUp, Bookmark, Columns3, Download, Loader2, Lock, Mail, SlidersHorizontal, Trash2, Users } from 'lucide-react';
import Select from '@/app/components/common/Select';
import DateField from '@/app/components/common/DateField';
import Switch from '@/app/components/common/Switch';
import Floating from '@/app/components/common/Floating';
import { Pager } from '@/app/components/common/Pager';
import { LoadError, SuccessAlert } from '@/app/components/common/Alert';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { api } from '@/lib/axios';
import { useVocabulary } from '@/hooks/useVocabulary';
import { apiError, formatDate, todayISO } from '@/features/appointments/appointments';
import { changeOf, firstQuery, formatMetric, fromParams, isPreset, isReady, isSameReport, presetQuery, savedQuery, toBody, toParams, type BuilderOptions, type BuilderQuery, type BuilderResult, type FilterKey, type GroupKey, type MetricKey, type SavedReport } from '../builder';
import type { BuiltDownload } from './ReportDownloads';
import { BuilderChart } from './BuilderChart';
import { BuilderDetail } from './BuilderDetail';
import { SaveReport, ScheduleReports } from './BuilderPanels';
import { cardClass } from './ReportParts';

const quietButton = 'inline-flex items-center justify-center gap-2 px-4 py-2.5 text-sm font-semibold text-slate-600 bg-white border border-slate-200 rounded-xl hover:bg-slate-50 transition-colors disabled:opacity-50';
const TONES = { good: 'text-emerald-700', bad: 'text-rose-700', same: 'text-slate-500' };

const FILES: { kind: 'summary' | 'detail'; format: 'xlsx' | 'csv' | 'pdf'; title: string; text: string }[] = [
  { kind: 'summary', format: 'xlsx', title: 'Excel, resumen', text: 'La tabla que ves, con su total' },
  { kind: 'detail', format: 'xlsx', title: 'Excel, detalle', text: 'Una fila por cada cita o cobro' },
  { kind: 'summary', format: 'csv', title: 'CSV, resumen', text: 'Para abrirlo en otro programa' },
  { kind: 'detail', format: 'csv', title: 'CSV, detalle', text: 'Una fila por cada cita o cobro' },
  { kind: 'summary', format: 'pdf', title: 'PDF', text: 'Para imprimir, con tu logo' },
];

interface ReportBuilderProps {
  options: BuilderOptions;
  branches: { id: string; name: string }[];
  branchLocked: boolean;
  currency?: string;
  downloading: boolean;
  onDownload: (body: BuiltDownload) => void;
}

export function ReportBuilder({ options, branches, branchLocked, currency, downloading, onDownload }: ReportBuilderProps) {
  const vocab = useVocabulary();
  const [query, setQuery] = useState<BuilderQuery | null>(() => fromParams(window.location.search, options) ?? firstQuery(options));
  const [result, setResult] = useState<BuilderResult | null>(null);
  const [error, setError] = useState('');
  const [attempt, setAttempt] = useState(0);
  const [settled, setSettled] = useState('');
  const [saved, setSaved] = useState<SavedReport[]>([]);
  const [savedId, setSavedId] = useState('');
  const [panel, setPanel] = useState<'' | 'save' | 'schedule' | 'save-first'>('');
  const [menu, setMenu] = useState<'' | 'columns' | 'download'>('');
  const [moreFilters, setMoreFilters] = useState(() => Boolean(query?.filters.category_id || query?.filters.status));
  const [row, setRow] = useState<{ key: string; label: string } | null>(null);
  const [removing, setRemoving] = useState<SavedReport | null>(null);
  const [removeBusy, setRemoveBusy] = useState(false);
  const [notice, setNotice] = useState('');
  const [locked, setLocked] = useState(false);
  const columnsRef = useRef<HTMLButtonElement>(null);
  const downloadRef = useRef<HTMLButtonElement>(null);
  const closeMenu = useCallback(() => setMenu(''), []);

  const address = query ? toParams(query) : '';
  const turn = `${address}#${attempt}`;
  const loading = settled !== turn;

  useEffect(() => {
    if (!address) return;
    const url = `${window.location.pathname}?${address}${window.location.hash}`;
    if (`${window.location.pathname}${window.location.search}${window.location.hash}` !== url) window.history.replaceState(window.history.state, '', url);

    const wanted = fromParams(address, options);
    if (!wanted || !isReady(wanted)) return;
    let active = true;
    api.post<BuilderResult>('/reports/query', toBody(wanted))
      .then((res) => {
        if (!active) return;
        setResult(res.data);
        setError('');
      })
      .catch((err) => active && setError(apiError(err, 'No se pudo cargar el reporte.')))
      .finally(() => active && setSettled(turn));
    return () => { active = false; };
  }, [address, options, turn]);

  useEffect(() => {
    if (!options.unlocked) return;
    api.get<{ items: SavedReport[] }>('/reports/saved').then((res) => setSaved(res.data.items ?? [])).catch(() => undefined);
  }, [options.unlocked]);

  const shown = useMemo(() => options.metrics.filter((metric) => result?.query.metrics.includes(metric.key)), [options.metrics, result]);

  const detailQuery = useMemo(() => (result ? savedQuery(result.query) : null), [result]);

  if (!query) return <p className="text-sm text-slate-500">Tu cuenta no tiene reportes para ver aquí. Pídele el permiso a quien administra tu negocio.</p>;

  const change = (next: Partial<BuilderQuery>) => {
    setNotice('');
    setQuery({ ...query, page: 1, ...next });
  };
  const filter = (key: FilterKey, value: string | number) => {
    const filters = { ...query.filters };
    if (value) filters[key] = String(value);
    else delete filters[key];
    change({ filters });
  };
  const open = (next: BuilderQuery, id = '') => {
    setNotice('');
    setLocked(false);
    setSavedId(id);
    setMoreFilters(Boolean(next.filters.category_id || next.filters.status));
    setQuery(next);
  };

  const group = options.groups.find((item) => item.value === query.group);
  const drawnGroup = options.groups.find((item) => item.value === result?.query.group);
  const metric = options.metrics.find((item) => item.key === query.metric);
  const drawnMetric = options.metrics.find((item) => item.key === result?.query.metric);
  const activeSaved = saved.find((item) => item.id === savedId) ?? null;
  const preset = activeSaved ? undefined : options.presets.find((item) => !item.locked && isPreset(item, query));
  const allowed = options.unlocked ? options.metrics : options.metrics.filter((item) => options.presets.some((one) => !one.locked && one.group === query.group && one.metrics.includes(item.key)));
  const title = activeSaved?.name ?? preset?.label ?? `${metric?.label ?? ''} ${group?.label.toLowerCase() ?? ''}`;
  const changed = activeSaved ? !isSameReport(savedQuery(activeSaved.definition), query) : false;
  const pages = result ? Math.max(1, Math.ceil(result.count / result.per_page)) : 1;
  const hasFilters = Object.keys(query.filters).some((key) => key !== 'branch_id');
  const waitingDates = !isReady(query);

  const sortBy = (key: string) => change(query.sort === key ? { desc: !query.desc } : { sort: key, desc: key !== 'label' });
  const toggleColumn = (key: MetricKey) => {
    const metrics = query.metrics.includes(key) ? query.metrics.filter((item) => item !== key) : options.metrics.map((item) => item.key).filter((item) => item === key || query.metrics.includes(item));
    if (metrics.length === 0) return;
    change({ metrics, metric: metrics.includes(query.metric) ? query.metric : metrics[0], sort: query.sort === 'label' || metrics.includes(query.sort as MetricKey) ? query.sort : null });
  };

  const remove = async () => {
    if (!removing) return;
    setRemoveBusy(true);
    try {
      await api.delete(`/reports/saved/${removing.id}`);
      setSaved((items) => items.filter((item) => item.id !== removing.id));
      if (savedId === removing.id) setSavedId('');
      setNotice('Se borró el reporte guardado.');
    } catch (err) {
      setError(apiError(err, 'No se pudo borrar el reporte.'));
    } finally {
      setRemoving(null);
      setRemoveBusy(false);
    }
  };

  const picker = (key: FilterKey, name: string, all: string, list: { value: string; label: string }[]) => (
    <Select ariaLabel={name} placeholder={all} value={query.filters[key] ?? ''} onChange={(event) => filter(key, event.target.value)} options={list} />
  );
  const sortButton = (key: string, label: string, right: boolean, hint?: string) => (
    <button type="button" data-sort={key} title={hint} onClick={() => sortBy(key)} className={`inline-flex items-center gap-1 font-bold hover:text-brand-ink ${right ? 'justify-end' : ''}`}>
      {label}
      {query.sort === key && (query.desc ? <ArrowDown size={12} aria-hidden="true" /> : <ArrowUp size={12} aria-hidden="true" />)}
    </button>
  );
  const ariaSort = (key: string) => (query.sort === key ? (query.desc ? 'descending' as const : 'ascending' as const) : undefined);
  const itemClass = (active: boolean) => `shrink-0 lg:w-full text-left whitespace-nowrap lg:whitespace-normal rounded-lg px-3 py-2 text-sm transition-colors ${active ? 'bg-brand text-white font-semibold' : 'text-slate-700 hover:bg-slate-50'}`;

  return (
    <div className="space-y-4" data-report-builder>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="text-sm text-slate-500">Elige uno listo o arma el tuyo.{options.can_export ? ' Todo se puede descargar.' : ''}</p>
        <div className="grid grid-cols-2 sm:flex sm:flex-wrap gap-2 w-full sm:w-auto">
          {options.unlocked && <button type="button" data-save-open onClick={() => setPanel('save')} disabled={waitingDates} className={quietButton}><Bookmark size={15} /> Guardar este reporte</button>}
          {options.can_schedule && <button type="button" data-schedule-open onClick={() => setPanel('schedule')} className={quietButton}><Mail size={15} /> Enviar por correo</button>}
          {options.can_export && (
            <>
              <button ref={downloadRef} type="button" data-download-open aria-haspopup="menu" aria-expanded={menu === 'download'} disabled={downloading || waitingDates} onClick={() => setMenu(menu === 'download' ? '' : 'download')} className="col-span-2 inline-flex items-center justify-center gap-2 px-5 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover transition-colors disabled:opacity-50">
                {downloading ? <Loader2 size={15} className="animate-spin" /> : <Download size={15} />} Descargar
              </button>
              <Floating anchorRef={downloadRef} open={menu === 'download'} onClose={closeMenu} align="right" role="menu" ariaLabel="Descargar" className="w-64 overflow-y-auto rounded-xl border border-slate-200 bg-white p-1.5 shadow-lg">
                {FILES.map((file) => (
                  <button key={`${file.format}-${file.kind}`} type="button" role="menuitem" data-download={`${file.format}-${file.kind}`} onClick={() => { closeMenu(); onDownload({ query: toBody(query), kind: file.kind, format: file.format }); }} className="block w-full rounded-lg px-3 py-2 text-left hover:bg-slate-50">
                    <span className="block text-sm font-semibold text-slate-800">{file.title}</span>
                    <span className="block text-xs text-slate-500">{file.text}</span>
                  </button>
                ))}
              </Floating>
            </>
          )}
        </div>
      </div>

      <SuccessAlert message={notice} />

      <div className="grid gap-4 lg:grid-cols-[13rem_minmax(0,1fr)] items-start">
        <nav aria-label="Reportes" className={`${cardClass} p-2 lg:p-3 min-w-0`}>
          <div className="flex lg:block gap-1 overflow-x-auto lg:overflow-visible lg:space-y-0.5">
            <p className="hidden lg:block px-3 pt-1 pb-2 text-sm font-extrabold text-brand-ink">Listos</p>
            {options.presets.map((item) => (
              <button key={item.key} type="button" data-preset={item.key} aria-current={preset?.key === item.key || undefined} onClick={() => (item.locked ? setLocked(true) : open({ ...presetQuery(item, options), filters: query.filters.branch_id ? { branch_id: query.filters.branch_id } : {} }))} className={itemClass(preset?.key === item.key)}>
                {item.label}{item.locked && <Lock size={12} className="inline ml-1.5 -mt-0.5" aria-label="Viene con Analítica avanzada" />}
              </button>
            ))}
            {saved.length > 0 && <p className="hidden lg:block px-3 pt-4 pb-2 text-sm font-extrabold text-brand-ink">Guardados</p>}
            {saved.map((item) => (
              <div key={item.id} className="flex shrink-0 items-center gap-0.5" data-saved={item.id}>
                <button type="button" aria-current={savedId === item.id || undefined} title={item.by ? `Lo compartió ${item.by}` : undefined} onClick={() => open(savedQuery(item.definition), item.id)} className={`${itemClass(savedId === item.id)} lg:flex-1 min-w-0`}>
                  {item.name}{item.shared && <Users size={12} className="inline ml-1.5 -mt-0.5" aria-label={item.by ? `Compartido por ${item.by}` : 'Compartido con tu equipo'} />}
                </button>
                {item.mine && <button type="button" aria-label={`Borrar ${item.name}`} onClick={() => setRemoving(item)} className="p-2 rounded-lg text-slate-500 hover:text-rose-700 hover:bg-rose-50"><Trash2 size={14} /></button>}
              </div>
            ))}
          </div>
        </nav>

        <div className="space-y-4 min-w-0">
          {(locked || !options.unlocked) && (
            <div className={`${cardClass} p-4 flex items-start gap-3`} data-builder-locked>
              <Lock size={16} className="text-slate-500 mt-0.5 shrink-0" />
              <p className="text-sm text-slate-600"><strong className="text-brand-ink">{locked ? 'Este reporte viene con el módulo Analítica avanzada.' : 'Con el módulo Analítica avanzada armas los tuyos.'}</strong> Trae filtros, más columnas, la comparación con el periodo anterior, reportes guardados y envíos por correo. Si tu plan la incluye, enciéndela en Configuración → Módulos.</p>
            </div>
          )}

          <div className="grid grid-cols-2 xl:grid-cols-5 gap-2" data-builder-filters>
            <Select ariaLabel="Periodo" clearable={false} value={query.period} onChange={(event) => change({ period: String(event.target.value) })} options={options.periods} />
            {query.period === 'custom' && (
              <>
                <DateField ariaLabel="Desde" placeholder="Desde" value={query.from ?? ''} max={query.to ?? todayISO()} onChange={(value) => change({ from: value || null })} />
                <DateField ariaLabel="Hasta" placeholder="Hasta" value={query.to ?? ''} min={query.from ?? undefined} max={todayISO()} onChange={(value) => change({ to: value || null })} />
              </>
            )}
            {branches.length > 1 && !branchLocked && picker('branch_id', 'Sede', 'Todas las sedes', branches.map((item) => ({ value: item.id, label: item.name })))}
            {options.unlocked && (
              <>
                {options.professionals.length > 1 && picker('professional_id', vocab.pro, `${vocab.pro}: ${vocab.pick('pro', 'todos', 'todas')}`, options.professionals)}
                {picker('service_id', 'Servicio', 'Servicio: todos', options.services)}
                {picker('channel', 'Canal', 'Canal: todos', options.channels)}
                {picker('payment', 'Medio de pago', 'Pago: todos', options.payments)}
                {moreFilters && options.categories.length > 0 && picker('category_id', 'Categoría', 'Categoría: todas', options.categories)}
                {moreFilters && picker('status', 'Estado de la cita', 'Estado: todos', options.statuses)}
              </>
            )}
          </div>
          {(options.unlocked || hasFilters) && <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
          {options.unlocked && <span className="flex items-center gap-2 text-sm text-slate-600"><Switch checked={query.compare} onChange={(compare) => change({ compare, page: query.page })} label="Comparar con el periodo anterior" /> Comparar con el periodo anterior</span>}
          {options.unlocked && !moreFilters && <button type="button" data-more-filters onClick={() => setMoreFilters(true)} className="inline-flex items-center gap-1.5 text-xs font-bold text-brand-accent hover:text-brand-ink"><SlidersHorizontal size={13} /> Más filtros</button>}
          {hasFilters && <button type="button" data-clear-filters onClick={() => change({ filters: query.filters.branch_id ? { branch_id: query.filters.branch_id } : {} })} className="text-xs font-bold text-brand-accent hover:text-brand-ink">Quitar filtros</button>}
          </div>}

          <LoadError message={error} onRetry={() => setAttempt((value) => value + 1)} />
          {waitingDates && <p className="text-sm text-slate-500">Elige desde y hasta qué día.</p>}
          {loading && !result && !waitingDates && <p className="text-sm text-slate-500">Cargando el reporte...</p>}

          {result && drawnMetric && drawnGroup && (
            <div className={`space-y-4 transition-opacity ${loading || waitingDates ? 'opacity-60' : ''}`} aria-busy={loading}>
              <div className="grid grid-cols-2 xl:grid-cols-4 gap-3">
                {shown.slice(0, 4).map((item) => {
                  const diff = result.previous ? changeOf(item, result.totals[item.key], result.previous[item.key]) : null;
                  const absent = result.missing[item.key];
                  return (
                    <button key={item.key} type="button" data-figure={item.key} aria-pressed={query.metric === item.key} title={item.hint} onClick={() => change({ metric: item.key, page: query.page })} className={`text-left bg-white rounded-2xl border-2 px-4 py-3 transition-colors ${query.metric === item.key ? 'border-brand' : 'border-transparent shadow-xs hover:border-slate-200'}`}>
                      <span className="block text-xs font-semibold text-slate-500">{item.label}</span>
                      <span className="block mt-0.5 text-lg sm:text-xl font-extrabold tracking-tight text-brand-ink break-words" data-figure-value>{absent ? 'No aplica' : formatMetric(item, result.totals[item.key], currency)}</span>
                      {absent ? <span className="block mt-0.5 text-xs text-slate-500">{absent}</span> : diff && <span className={`block mt-0.5 text-xs font-semibold ${TONES[diff.tone]}`} data-figure-change={diff.tone}>{diff.text}</span>}
                    </button>
                  );
                })}
              </div>

              <section className={cardClass}>
                <div className="px-5 sm:px-6 pt-5 pb-4 flex flex-wrap items-center justify-between gap-3">
                  <div>
                    <h2 className="text-base font-extrabold text-brand-ink" data-builder-title>{title}{changed ? ' (con cambios)' : ''}</h2>
                    <p className="text-xs text-slate-500 mt-0.5">{drawnMetric.label} · del {formatDate(result.range.from, { day: 'numeric', month: 'long' })} al {formatDate(result.range.to, { day: 'numeric', month: 'long', year: 'numeric' })}</p>
                  </div>
                  {options.unlocked && (
                    <div className="flex items-center gap-3">
                      <div className="w-48"><Select ariaLabel="Agrupar por" clearable={false} value={query.group} onChange={(event) => change({ group: event.target.value as GroupKey, sort: null })} options={options.groups} /></div>
                    </div>
                  )}
                </div>
                {result.missing[drawnMetric.key]
                  ? <p className="px-6 pb-6 text-sm text-slate-500">{result.missing[drawnMetric.key]}</p>
                  : <BuilderChart points={result.chart} group={drawnGroup.value} key={`${drawnGroup.value}-${drawnMetric.key}-${result.range.from}`} time={drawnGroup.time} metric={drawnMetric} currency={currency} />}
              </section>

              <section className={cardClass}>
                <div className="px-5 sm:px-6 pt-5 pb-3 flex items-center justify-between gap-3">
                  <h2 className="text-base font-extrabold text-brand-ink">Detalle</h2>
                  <button ref={columnsRef} type="button" data-columns-open aria-expanded={menu === 'columns'} onClick={() => setMenu(menu === 'columns' ? '' : 'columns')} className={quietButton}><Columns3 size={15} /> Columnas</button>
                  <Floating anchorRef={columnsRef} open={menu === 'columns'} onClose={closeMenu} align="right" role="group" ariaLabel="Columnas" className="w-64 overflow-y-auto rounded-xl border border-slate-200 bg-white p-2 shadow-lg">
                    {allowed.map((item) => (
                      <label key={item.key} className="flex items-center gap-2 rounded-lg px-2 py-1.5 text-sm text-slate-700 hover:bg-slate-50 cursor-pointer">
                        <input type="checkbox" data-column={item.key} checked={query.metrics.includes(item.key)} disabled={query.metrics.length === 1 && query.metrics.includes(item.key)} onChange={() => toggleColumn(item.key)} className="rounded border-slate-300 accent-brand cursor-pointer" />
                        {item.label}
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
                            <th aria-sort={ariaSort('label')} className="px-5 sm:px-6 py-2.5 text-left">{sortButton('label', drawnGroup.title, false)}</th>
                            {shown.map((item) => <th key={item.key} aria-sort={ariaSort(item.key)} className="px-4 py-2.5 text-right whitespace-nowrap">{sortButton(item.key, item.label, true, item.hint)}</th>)}
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                          {result.rows.map((item) => (
                            <tr key={item.key} data-builder-row={item.key} onClick={() => setRow(item)} className="cursor-pointer hover:bg-slate-50">
                              <td className="px-5 sm:px-6 py-3 min-w-44"><button type="button" className="text-left font-semibold text-brand-accent underline underline-offset-2 hover:text-brand-ink">{item.label}</button></td>
                              {shown.map((column) => <td key={column.key} className="px-4 py-3 text-right tabular-nums whitespace-nowrap text-slate-700">{result.missing[column.key] ? 'No aplica' : formatMetric(column, item.values[column.key], currency)}</td>)}
                            </tr>
                          ))}
                        </tbody>
                        <tfoot>
                          <tr className="border-t-2 border-slate-200 font-bold text-slate-900" data-builder-total>
                            <td className="px-5 sm:px-6 py-3">Total</td>
                            {shown.map((column) => <td key={column.key} className="px-4 py-3 text-right tabular-nums whitespace-nowrap">{result.missing[column.key] ? 'No aplica' : formatMetric(column, result.totals[column.key], currency)}</td>)}
                          </tr>
                        </tfoot>
                      </table>
                    </div>
                    <div className="px-5 sm:px-6 py-4 border-t border-slate-100 flex flex-wrap items-center justify-between gap-3">
                      <p className="text-xs text-slate-500">Toca una fila para ver las citas o cobros que la forman.{shown.some((item) => item.key === 'customers' || item.key === 'new_customers') && drawnGroup.value !== 'customer' ? ' En personas, el total cuenta a cada una una sola vez: no es la suma de las filas.' : ''}</p>
                      {pages > 1 && <Pager page={result.page} pages={pages} onChange={(page) => change({ page })} />}
                    </div>
                  </>
                )}
              </section>
            </div>
          )}
        </div>
      </div>

      {row && detailQuery && <BuilderDetail key={row.key} row={row} query={detailQuery} options={options} currency={currency} onClose={() => setRow(null)} />}
      {(panel === 'save' || panel === 'save-first') && (
        <SaveReport query={query} current={activeSaved} suggestion={title.slice(0, 80)} onClose={() => setPanel('')} onSaved={(item) => {
          setSaved((items) => [...items.filter((one) => one.id !== item.id), item].sort((a, b) => a.name.localeCompare(b.name, 'es')));
          setSavedId(item.id);
          setNotice(item.shared ? 'Reporte guardado y compartido con tu equipo.' : 'Reporte guardado.');
          setPanel(panel === 'save-first' ? 'schedule' : '');
        }} />
      )}
      {panel === 'schedule' && <ScheduleReports saved={saved} initialId={savedId} onSaveFirst={() => setPanel('save-first')} onClose={() => setPanel('')} />}
      <AppModal isOpen={removing !== null} variant="danger" title="¿Borrar este reporte guardado?" message={`Se borra «${removing?.name ?? ''}»${removing?.shared ? ', también para tu equipo' : ''}, y se detienen sus envíos por correo. Tus datos no cambian.`} confirmText="Borrar" onConfirm={() => void remove()} onClose={() => setRemoving(null)} isLoading={removeBusy} />
    </div>
  );
}
