'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { AlarmClock, BellRing, CircleHelp, Download, Filter, Loader2, Percent, Search, Settings2, UserPlus, Wallet, X } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import Select from '@/app/components/common/Select';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { ErrorAlert, LoadError, SuccessAlert } from '@/app/components/common/Alert';
import { downloadBlob } from '@/app/components/ui/table/exportTable';
import { inputClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import { NO_OPTIONS, isConflict, STAGE_LABEL, card, money, pct, type Lead, type LeadBoardData, type LeadColumn, type LeadDetailData, type LeadOptions, type Stage } from './leads';
import { Labeled, LostForm, SaveButton, ghost, type LostValues } from './crm/ui';
import LeadBoard from './crm/LeadBoard';
import LeadsList from './crm/LeadsList';
import LeadTasksView from './crm/LeadTasksView';
import LeadResults from './crm/LeadResults';
import LeadSettings from './crm/LeadSettings';

const VIEWS = [
  { id: 'tablero', label: 'Tablero' },
  { id: 'lista', label: 'Lista' },
  { id: 'tareas', label: 'Tareas' },
  { id: 'resultados', label: 'Resultados' },
] as const;

type View = (typeof VIEWS)[number]['id'];
type Panel = '' | 'new' | 'lost' | 'recipients' | 'settings';

const FILTERS = ['q', 'business_type', 'channel', 'owner_id', 'stage', 'due'] as const;
type FilterKey = (typeof FILTERS)[number];

const EMPTY = { name: '', phone: '', email: '', business: '', business_type: '', heard_from: '', plan_id: '', owner_id: '', note: '' };

const moveCard = (columns: LeadColumn[], lead: Lead, from: Stage): LeadColumn[] =>
  columns.map((column) => {
    const value = Number(lead.monthly_value ?? 0);
    if (column.stage === from) return { ...column, count: Math.max(0, column.count - 1), value: String(Math.max(0, Number(column.value) - value)), items: column.items.filter((item) => item.id !== lead.id) };
    if (column.stage === lead.stage) return { ...column, count: column.count + 1, value: String(Number(column.value) + value), items: [lead, ...column.items.filter((item) => item.id !== lead.id)] };
    return column;
  });

export default function FunnelPage() {
  const router = useRouter();
  const search = useSearchParams();
  const { user } = useAuth();
  const isAdmin = Boolean(user?.is_saas_admin);
  const asked = search.get('vista');
  const view: View = VIEWS.find((item) => item.id === asked)?.id ?? 'tablero';
  const filters = Object.fromEntries(FILTERS.map((key) => [key, search.get(key) ?? ''])) as Record<FilterKey, string>;
  const active = Object.fromEntries(Object.entries(filters).filter(([key, value]) => value && !(key === 'stage' && view !== 'lista') && !(key === 'due' && view === 'tareas')));
  const filterKey = JSON.stringify(active);
  const query = search.toString();

  const [board, setBoard] = useState<LeadBoardData | null>(null);
  const [text, setText] = useState(filters.q);
  const [error, setError] = useState('');
  const [loadError, setLoadError] = useState('');
  const [notice, setNotice] = useState('');
  const [panel, setPanel] = useState<Panel>('');
  const [losing, setLosing] = useState<Lead | null>(null);
  const [moving, setMoving] = useState('');
  const [loadingStage, setLoadingStage] = useState('');
  const [busy, setBusy] = useState(false);
  const [exporting, setExporting] = useState(false);
  const [formError, setFormError] = useState('');
  const [form, setForm] = useState(EMPTY);
  const [version, setVersion] = useState(0);
  const seq = useRef(0);

  const options: LeadOptions = board ?? NO_OPTIONS;
  const summary = board?.summary;

  const setParams = useCallback((values: Record<string, string>) => {
    const next = new URLSearchParams(query);
    Object.entries(values).forEach(([key, value]) => (value ? next.set(key, value) : next.delete(key)));
    router.replace(`/admin/funnel${next.toString() ? `?${next}` : ''}`, { scroll: false });
  }, [query, router]);

  const loadBoard = useCallback(() => {
    const id = ++seq.current;
    api.get<LeadBoardData>('/admin/web/leads', { params: JSON.parse(filterKey) })
      .then((res) => {
        if (id !== seq.current) return;
        setLoadError('');
        setBoard((current) => (res.data.columns.length === 1 && current ? { ...res.data, columns: current.columns } : res.data));
      })
      .catch((err) => { if (id === seq.current) setLoadError(apiError(err, 'No se pudieron cargar los interesados.')); });
  }, [filterKey]);

  useEffect(() => { loadBoard(); }, [loadBoard]);

  useEffect(() => {
    if (text === filters.q) return;
    const timer = window.setTimeout(() => setParams({ q: text.trim() }), 350);
    return () => window.clearTimeout(timer);
  }, [text, filters.q, setParams]);

  const refreshSummary = () => {
    api.get<LeadBoardData>('/admin/web/leads', { params: { stage: 'new' } }).then((res) => setBoard((current) => (current ? { ...current, summary: res.data.summary } : current))).catch(() => undefined);
  };

  const move = async (lead: Lead, stage: Stage, lost?: LostValues) => {
    if (stage === 'lost' && !lost) {
      setLosing(lead);
      setFormError('');
      setPanel('lost');
      return;
    }
    try {
      setMoving(lead.id);
      setBusy(true);
      setError('');
      setNotice('');
      const res = await api.put<LeadDetailData>(`/admin/web/leads/${lead.id}/stage`, { stage, from: lead.stage, ...lost });
      setBoard((current) => (current ? { ...current, columns: moveCard(current.columns, res.data.lead, lead.stage) } : current));
      setNotice(`${lead.name} pasó a ${STAGE_LABEL[stage]}.`);
      setPanel('');
      refreshSummary();
    } catch (err) {
      const message = apiError(err, 'No se pudo cambiar la etapa.');
      if (isConflict(err)) {
        setPanel('');
        setError(message);
        loadBoard();
      } else if (lost) setFormError(message);
      else setError(message);
    } finally {
      setMoving('');
      setBusy(false);
    }
  };

  const more = async (column: LeadColumn) => {
    const id = seq.current;
    try {
      setLoadingStage(column.stage);
      const res = await api.get<LeadBoardData>('/admin/web/leads', { params: { ...JSON.parse(filterKey), stage: column.stage, cursor: column.next_cursor } });
      const extra = res.data.columns[0];
      if (id !== seq.current) return;
      setBoard((current) => current && { ...current, columns: current.columns.map((item) => (item.stage === column.stage ? { ...item, count: extra.count, value: extra.value, next_cursor: extra.next_cursor, items: [...item.items, ...extra.items.filter((lead) => !item.items.some((old) => old.id === lead.id))] } : item)) });
    } catch (err) {
      setError(apiError(err, 'No se pudieron cargar más interesados.'));
    } finally { setLoadingStage(''); }
  };

  const create = async (event: React.FormEvent) => {
    event.preventDefault();
    try {
      setBusy(true);
      setFormError('');
      await api.post('/admin/web/leads', Object.fromEntries(Object.entries(form).map(([key, value]) => [key, value.trim() || null])));
      setPanel('');
      setNotice('Interesado agregado.');
      setForm(EMPTY);
      loadBoard();
      setVersion((n) => n + 1);
    } catch (err) {
      setFormError(apiError(err, 'No se pudo agregar al interesado.'));
    } finally { setBusy(false); }
  };

  const download = async () => {
    try {
      setExporting(true);
      setError('');
      const res = await api.get<Blob>('/admin/web/leads/export', { params: JSON.parse(filterKey), responseType: 'blob' });
      downloadBlob(res.data, 'Interesados.xlsx');
    } catch {
      setError('No se pudo descargar la lista. Inténtalo de nuevo.');
    } finally { setExporting(false); }
  };

  const openPanel = (next: Panel) => { setFormError(''); setPanel(next); };
  const field = (key: keyof typeof EMPTY) => ({ value: form[key], onChange: (e: { target: { value: string | number } }) => setForm({ ...form, [key]: String(e.target.value) }) });

  const figures = summary ? [
    { key: 'open', label: 'Interesados activos', value: summary.open, hint: `${money(summary.currency_symbol, summary.monthly_value)} al mes si todos pagan`, icon: <Wallet size={18} /> },
    { key: 'late', label: 'Tareas vencidas', value: summary.late_tasks, hint: 'Ver las tareas', icon: <AlarmClock size={18} />, onClick: () => setParams({ vista: 'tareas' }) },
    { key: 'without', label: 'Sin próxima tarea', value: summary.without_task, hint: 'Nadie quedó en escribirles', icon: <CircleHelp size={18} />, onClick: () => setParams({ vista: 'lista', due: 'none', stage: '' }) },
    { key: 'rate', label: 'Terminan pagando', value: pct(summary.paid_rate), hint: `De los que llegaron en ${summary.paid_days} días`, icon: <Percent size={18} />, onClick: () => setParams({ vista: 'resultados' }) },
  ] : [];

  return (
    <div className="space-y-5 pb-10 font-sans" data-funnel-page>
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="flex items-center gap-2.5 text-2xl font-black text-brand-ink tracking-tight"><Filter className="w-6 h-6 text-brand-accent" /> Interesados</h1>
          <p className="text-sm text-slate-500 font-medium">Del primer contacto al pago, con lo que sigue para cada uno.</p>
        </div>
        <div className="flex flex-wrap gap-2">
          {isAdmin && (
            <>
              <button type="button" data-open-recipients onClick={() => openPanel('recipients')} className={ghost}><BellRing size={14} /> Quién recibe los pedidos</button>
              <button type="button" data-open-settings onClick={() => openPanel('settings')} className={ghost}><Settings2 size={14} /> Ajustes</button>
              <button type="button" data-export-leads disabled={exporting} onClick={download} className={ghost}>{exporting ? <Loader2 size={14} className="animate-spin" /> : <Download size={14} />} Exportar</button>
            </>
          )}
          <button type="button" data-new-lead onClick={() => openPanel('new')} className="inline-flex items-center gap-1.5 px-4 py-2 text-xs font-bold text-white bg-brand rounded-lg hover:bg-brand-hover cursor-pointer"><UserPlus size={14} /> Nuevo interesado</button>
        </div>
      </div>

      <div aria-live="polite" className="space-y-2"><SuccessAlert message={notice} /><ErrorAlert message={error} /></div>
      <LoadError message={loadError} onRetry={loadBoard} />

      <div className="grid grid-cols-2 xl:grid-cols-4 gap-2 sm:gap-3" data-lead-figures>
        {figures.map((item) => {
          const body = (<><span className="flex items-center justify-between gap-2 text-xs font-semibold text-slate-600">{item.label}<span className="text-brand-accent">{item.icon}</span></span><span className="block text-2xl font-black text-brand-ink">{item.value}</span><span className="block text-xs text-slate-500">{item.hint}</span></>);
          return item.onClick
            ? <button key={item.key} type="button" data-figure={item.key} onClick={item.onClick} className={`${card} p-3 sm:p-4 text-left hover:border-brand-accent cursor-pointer`}>{body}</button>
            : <div key={item.key} data-figure={item.key} className={`${card} p-3 sm:p-4`}>{body}</div>;
        })}
      </div>

      <nav aria-label="Vistas de interesados" className="flex flex-wrap gap-x-1 border-b border-slate-200">
        {VIEWS.map((item) => <button key={item.id} type="button" data-view={item.id} aria-current={view === item.id ? 'page' : undefined} onClick={() => setParams({ vista: item.id === 'tablero' ? '' : item.id })} className={`px-2 sm:px-4 py-2.5 text-[13px] sm:text-sm font-bold border-b-2 -mb-px cursor-pointer ${view === item.id ? 'border-brand-accent text-brand-ink' : 'border-transparent text-slate-500 hover:text-brand-ink'}`}>{item.label}</button>)}
      </nav>

      {view !== 'resultados' && (
        <div className="grid grid-cols-1 min-[420px]:grid-cols-2 lg:grid-cols-5 gap-3 items-end" role="search" data-lead-filters>
          <div className="relative"><Search size={15} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-500" /><input aria-label="Buscar interesado" value={text} maxLength={100} onChange={(e) => setText(e.target.value)} placeholder="Nombre, negocio o celular" className={`${inputClass} pl-9`} /></div>
          <Select ariaLabel="Rubro" value={filters.business_type} onChange={(e) => setParams({ business_type: String(e.target.value) })} options={options.business_types} placeholder="Todos los rubros" />
          <Select ariaLabel="Canal" value={filters.channel} onChange={(e) => setParams({ channel: String(e.target.value) })} options={options.channels} placeholder="Todos los canales" />
          <Select ariaLabel="Responsable" value={filters.owner_id} onChange={(e) => setParams({ owner_id: String(e.target.value) })} options={[...(user?.id ? [{ value: user.id, label: 'Los míos' }] : []), { value: 'none', label: 'Sin responsable' }, ...options.owners.filter((owner) => owner.value !== user?.id)]} placeholder="Todo el equipo" />
          {view !== 'tareas' && <Select ariaLabel="Vencimiento" value={filters.due} onChange={(e) => setParams({ due: String(e.target.value) })} options={[{ value: 'today', label: 'Tarea para hoy' }, { value: 'late', label: 'Tarea vencida' }, { value: 'none', label: 'Sin próxima tarea' }]} placeholder="Cualquier vencimiento" />}
          {view === 'lista' && <Select ariaLabel="Etapa" value={filters.stage} onChange={(e) => setParams({ stage: String(e.target.value) })} options={options.stages} placeholder="Todas las etapas" />}
          {Object.keys(active).length > 0 && <button type="button" data-clear-filters onClick={() => { setText(''); setParams(Object.fromEntries(FILTERS.map((key) => [key, '']))); }} className={ghost}><X size={14} /> Quitar filtros</button>}
        </div>
      )}

      {view === 'tablero' && (board ? <LeadBoard columns={board.columns} symbol={board.summary.currency_symbol} moving={moving} loadingStage={loadingStage} onMove={move} onMore={more} /> : !loadError && <Loader2 className="animate-spin text-slate-500" />)}
      {view === 'lista' && <LeadsList key={version} params={active} />}
      {view === 'tareas' && <LeadTasksView params={active} onChanged={refreshSummary} />}
      {view === 'resultados' && <LeadResults days={summary?.paid_days ?? 90} />}

      <FormDrawer isOpen={panel === 'new'} onClose={() => setPanel('')} title="Nuevo interesado" subtitle="Alguien que te escribió o llamó" icon={<UserPlus size={18} />}>
        <form className="space-y-4" data-lead-form onSubmit={create}>
          <Labeled label="Nombre" htmlFor="lead-name"><input id="lead-name" maxLength={150} {...field('name')} className={inputClass} /></Labeled>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <Labeled label="Celular" htmlFor="lead-phone"><input id="lead-phone" maxLength={30} inputMode="tel" {...field('phone')} className={inputClass} /></Labeled>
            <Labeled label="Correo" htmlFor="lead-email"><input id="lead-email" maxLength={190} {...field('email')} className={inputClass} /></Labeled>
          </div>
          <Labeled label="Negocio" htmlFor="lead-business"><input id="lead-business" maxLength={200} {...field('business')} className={inputClass} /></Labeled>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <Labeled label="Rubro"><Select ariaLabel="Rubro del interesado" {...field('business_type')} options={options.business_types} placeholder="Elige el rubro" /></Labeled>
            <Labeled label="Cómo nos conoció"><Select ariaLabel="Cómo nos conoció" {...field('heard_from')} options={options.heard_from} placeholder="Sin anotar" /></Labeled>
            <Labeled label="Plan que le interesa"><Select ariaLabel="Plan que le interesa" {...field('plan_id')} options={options.plans} placeholder="Aún no sabe" /></Labeled>
            <Labeled label="Responsable"><Select ariaLabel="Responsable del interesado" {...field('owner_id')} options={options.owners} placeholder="Sin responsable" /></Labeled>
          </div>
          <Labeled label="Nota (opcional)" htmlFor="lead-note"><textarea id="lead-note" rows={3} maxLength={2000} {...field('note')} className={inputClass} /></Labeled>
          <ErrorAlert message={formError} />
          <SaveButton busy={busy} name="lead" disabled={form.name.trim().length < 2 || (!form.phone.trim() && !form.email.trim())}>Agregar interesado</SaveButton>
        </form>
      </FormDrawer>

      <FormDrawer isOpen={panel === 'lost' && Boolean(losing)} onClose={() => setPanel('')} title={`Marcar como perdido a ${losing?.name ?? ''}`} icon={<X size={18} />}>
        {losing && <LostForm key={losing.id} reasons={options.lost_reasons} busy={busy} error={formError} onSave={(values) => move(losing, 'lost', values)} />}
      </FormDrawer>

      <FormDrawer isOpen={panel === 'recipients'} onClose={() => setPanel('')} title="Quién recibe los pedidos" subtitle="Demostraciones pedidas desde la página" icon={<BellRing size={18} />}>
        <LeadSettings mode="recipients" onSaved={(message) => { setPanel(''); setNotice(message); }} />
      </FormDrawer>
      <FormDrawer isOpen={panel === 'settings'} onClose={() => setPanel('')} title="Ajustes de Interesados" icon={<Settings2 size={18} />}>
        <LeadSettings mode="settings" onSaved={(message) => { setPanel(''); setNotice(message); loadBoard(); }} />
      </FormDrawer>
    </div>
  );
}
