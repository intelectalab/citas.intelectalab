'use client';

import Badge from '@/app/components/common/Badge';
import { useCallback, useEffect, useState } from 'react';
import { AlertTriangle, Building2, CalendarClock, CalendarOff, ChevronRight, DoorOpen, Edit2, PlayCircle, Send, Trash2, UserRound } from 'lucide-react';
import type { DateRange } from '@/app/components/ui/table/dateFilters';
import { DataTable, type Column, type ExportColumn, type FilterConfig, type MetricCardItem } from '@/app/components/ui/table/DataTable';
import styles from '@/app/components/ui/table/DataTable.module.css';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { api } from '@/lib/axios';
import { suggestPlural, useVocabulary } from '@/hooks/useVocabulary';
import { useAppointmentPanels } from '@/features/appointments/components/useAppointmentPanels';
import { addDays, apiError, dateOf, formatDateTime, statusStyle, timeOf } from '@/features/appointments/appointments';
import ResolveAffected, { ResolveResult, type ResolveOutcome } from './ResolveAffected';
import FormBlock from './FormBlock';
import HolidaysTable from './HolidaysTable';
import { KIND_STYLES, STATE_LABELS, durationLabel, isAllDay, rangeLabel, type Block, type BlockOptions } from '../blocks';
import { ProfessionalLink } from '@/app/components/common/PersonLink';
import Can from '@/app/components/common/Can';
import Switch from '@/app/components/common/Switch';
import type { SedesSchemas } from '@/types/panel';

const PERIODS = [
  { id: 'current', label: 'Vigentes y próximos' },
  { id: 'past', label: 'Anteriores' },
];

const HOLIDAYS_TAB = 'holidays';

const CARDS: { id: string; title: string; match: (b: Block) => boolean; icon: React.ReactNode; color: string; active: string; hover: string }[] = [
  { id: 'current', title: 'En curso ahora', match: (b) => b.state === 'current', icon: <PlayCircle size={18} />, color: 'text-emerald-600', active: 'border-emerald-500 ring-2 ring-emerald-500/20', hover: 'hover:border-emerald-300' },
  { id: 'upcoming', title: 'Próximos', match: (b) => b.state === 'upcoming', icon: <CalendarClock size={18} />, color: 'text-sky-600', active: 'border-sky-500 ring-2 ring-sky-500/20', hover: 'hover:border-sky-300' },
  { id: 'branch', title: 'Cierres de sede', match: (b) => b.scope === 'branch', icon: <Building2 size={18} />, color: 'text-violet-600', active: 'border-violet-500 ring-2 ring-violet-500/20', hover: 'hover:border-violet-300' },
  { id: 'room', title: 'Salas y equipos', match: (b) => b.scope === 'room', icon: <DoorOpen size={18} />, color: 'text-teal-600', active: 'border-teal-500 ring-2 ring-teal-500/20', hover: 'hover:border-teal-300' },
  { id: 'affected', title: 'Con citas dentro', match: (b) => b.affected_count > 0, icon: <AlertTriangle size={18} />, color: 'text-amber-600', active: 'border-amber-500 ring-2 ring-amber-500/20', hover: 'hover:border-amber-300' },
];

const normalize = (value: string) => value.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

export default function BlocksTable() {
  const vocab = useVocabulary();
  const [blocks, setBlocks] = useState<Block[]>([]);
  const [options, setOptions] = useState<BlockOptions | null>(null);
  const [period, setPeriod] = useState('current');
  const [searchTerm, setSearchTerm] = useState('');
  const [filters, setFilters] = useState<Record<string, any>>({ kind: '', professional_id: '', branch_id: '' });
  const [activeCard, setActiveCard] = useState('');
  const [pastRange, setPastRange] = useState<DateRange | null>(null);

  const [formOpen, setFormOpen] = useState(false);
  const [editing, setEditing] = useState<Block | null>(null);
  const [deleting, setDeleting] = useState<Block | null>(null);
  const [deleteBusy, setDeleteBusy] = useState(false);
  const [deleteError, setDeleteError] = useState('');
  const [deleteSeries, setDeleteSeries] = useState(false);
  const [reviewing, setReviewing] = useState<Block | null>(null);
  const [reviewLoading, setReviewLoading] = useState(false);
  const [notifyBusy, setNotifyBusy] = useState(false);
  const [notifyResult, setNotifyResult] = useState<{ ok: boolean; text: string } | null>(null);
  const [resolveResult, setResolveResult] = useState<ResolveOutcome | null>(null);
  const [holidayCount, setHolidayCount] = useState<number | undefined>(undefined);

  const load = useCallback(() => {
    if (period === HOLIDAYS_TAB) return;

    api.get<SedesSchemas['Block'][]>('/availability-blocks', { params: { period, ...(period === 'past' && pastRange ? { from: pastRange.from, to: addDays(pastRange.to, 1) } : {}) } })
      .then((res) => setBlocks(Array.isArray(res.data) ? res.data : []))
      .catch((error) => { console.error('Error al cargar bloqueos:', error); setBlocks([]); });
  }, [period, pastRange]);

  const openReview = useCallback((id: string) => {
    setReviewLoading(true);
    api.get<SedesSchemas['Block']>(`/availability-blocks/${id}`)
      .then((res) => { setReviewing(res.data); })
      .catch(() => setReviewing(null))
      .finally(() => setReviewLoading(false));
  }, []);

  const notifyCustomers = async () => {
    if (!reviewing) return;

    try {
      setNotifyBusy(true);
      const res = await api.post<SedesSchemas['BlockCustomersNotified']>(`/availability-blocks/${reviewing.id}/notify-customers`);
      setNotifyResult({ ok: res.data.sent > 0, text: res.data.message });
    } catch (err) {
      setNotifyResult({ ok: false, text: apiError(err, 'No se pudo avisar a los clientes.') });
    } finally {
      setNotifyBusy(false);
    }
  };

  const reviewingId = reviewing?.id;
  const refresh = useCallback(() => {
    load();
    if (reviewingId) openReview(reviewingId);
  }, [load, openReview, reviewingId]);

  const { openDetail, panels, isOpen: appointmentOpen } = useAppointmentPanels(refresh);

  useEffect(() => { load(); }, [load]);

  useEffect(() => {
    api.get<SedesSchemas['BlockOptions']>('/availability-blocks/options')
      .then((res) => setOptions(res.data))
      .catch(() => setOptions(null));

    api.get<SedesSchemas['HolidayList']>('/holidays')
      .then((res) => setHolidayCount((res.data.holidays ?? []).length))
      .catch(() => setHolidayCount(undefined));
  }, []);

  const tabs = [
    ...PERIODS.map((p) => ({ id: p.id, label: p.label, count: p.id === period ? blocks.length : undefined })),
    { id: HOLIDAYS_TAB, label: 'Feriados', count: holidayCount },
  ];
  const changeTab = (id: string) => { setPeriod(id); setActiveCard(''); };

  const handleFilterChange = (filterId: string, value: any) => setFilters((current) => ({ ...current, [filterId]: value }));

  const confirmDelete = async () => {
    if (!deleting) return;

    try {
      setDeleteBusy(true);
      setDeleteError('');
      await api.delete(`/availability-blocks/${deleting.id}`, { params: deleting.series_id && deleteSeries ? { scope: 'following' } : undefined });
      setDeleting(null);
      load();
    } catch (err) {
      setDeleteError(apiError(err, 'No se pudo eliminar el bloqueo.'));
    } finally {
      setDeleteBusy(false);
    }
  };

  const card = CARDS.find((c) => c.id === activeCard);
  const term = normalize(searchTerm.trim());
  const rows = blocks.filter((b) =>
    (!card || card.match(b))
    && (!filters.kind || b.kind === filters.kind)
    && (!filters.professional_id || b.professional_id === filters.professional_id)
    && (!filters.branch_id || b.branch_id === filters.branch_id || (b.scope === 'professional' && !b.branch_id))
    && (!term || normalize(`${b.reason ?? ''} ${b.professional?.display_name ?? ''} ${b.room?.name ?? ''} ${b.branch?.name ?? ''} ${b.kind_label} ${b.created_by_name ?? ''}`).includes(term)),
  );

  const metricCards: MetricCardItem[] = [
    {
      title: period === 'past' ? 'Bloqueos anteriores' : 'Bloqueos vigentes',
      value: blocks.length,
      icon: <CalendarOff size={18} />,
      iconColorClass: 'text-slate-500',
      borderColorClass: !activeCard ? 'border-slate-400 ring-2 ring-slate-400/20' : 'hover:border-slate-300',
      onClick: () => setActiveCard(''),
    },
    ...CARDS.filter((item) => (period === 'current' || item.id === 'branch' || item.id === 'room') && (item.id !== 'room' || (options?.rooms?.length ?? 0) > 0)).map((item) => ({
      title: item.title,
      value: blocks.filter(item.match).length,
      icon: item.icon,
      iconColorClass: item.color,
      borderColorClass: activeCard === item.id ? item.active : item.hover,
      onClick: () => setActiveCard((current) => (current === item.id ? '' : item.id)),
    })),
  ];

  const kindOptions = [...(options?.professional_kinds ?? []), ...(options?.branch_kinds ?? [])]
    .filter((kind, index, all) => all.findIndex((k) => k.key === kind.key) === index)
    .map((kind) => ({ label: kind.label, value: kind.key }));

  const filterConfigs: FilterConfig[] = [
    { id: 'kind', label: 'Tipo', type: 'select', options: kindOptions },
    { id: 'professional_id', label: vocab.pro, type: 'select', options: (options?.professionals ?? []).map((p) => ({ label: p.display_name, value: p.id })) },
    ...((options?.branches.length ?? 0) > 1
      ? [{ id: 'branch_id', label: 'Sede', type: 'select' as const, options: options!.branches.map((b) => ({ label: b.name, value: b.id })) }]
      : []),
  ];

  const exportColumns: ExportColumn<Block>[] = [
    { header: 'Aplica a', value: (b) => b.professional?.display_name ?? b.room?.name ?? b.branch?.name ?? '' },
    { header: 'Alcance', value: (b) => (b.scope === 'room' ? (b.room?.kind === 'equipment' ? 'Equipo' : 'Sala') : b.scope === 'branch' || !b.professional ? 'Toda la sede' : vocab.pro) },
    { header: 'Sede', value: (b) => b.branch?.name ?? '' },
    { header: 'Tipo', value: (b) => b.kind_label },
    { header: 'Motivo', value: (b) => b.reason ?? '' },
    { header: 'Cuándo', value: (b) => rangeLabel(b) },
    { header: 'Desde', type: 'date', value: (b) => dateOf(b.starts_at) },
    { header: 'Hasta', type: 'date', value: (b) => (isAllDay(b) ? addDays(dateOf(b.ends_at), -1) : dateOf(b.ends_at)) },
    { header: 'Duración', value: (b) => durationLabel(b) },
    { header: 'Estado', value: (b) => STATE_LABELS[b.state].label },
    { header: 'Citas dentro', type: 'number', value: (b) => b.affected_count },
    { header: 'Registrado por', value: (b) => b.created_by_name ?? '' },
  ];

  const columns: Column<Block>[] = [
    {
      header: 'Aplica a',
      cell: (b) => (
        <div key={`who-${b.id}`} className="flex items-center gap-3">
          <span className={`p-2 rounded-lg shrink-0 ${b.scope === 'branch' ? 'bg-violet-50 text-violet-600' : b.scope === 'room' ? 'bg-teal-50 text-teal-600' : 'bg-slate-100 text-slate-600'}`}>
            {b.scope === 'branch' ? <Building2 size={16} /> : b.scope === 'room' ? <DoorOpen size={16} /> : <UserRound size={16} />}
          </span>
          <div>
            {b.can_manage ? (
              <button
                type="button"
                data-edit={b.id}
                onClick={() => { setEditing(b); setFormOpen(true); }}
                className={`${styles.customerName} hover:text-brand-accent transition-colors text-left`}
              >
                {b.professional?.display_name ?? b.room?.name ?? b.branch?.name ?? '—'}
              </button>
            ) : (
              <span className={styles.customerName}>{b.professional?.display_name ?? b.room?.name ?? b.branch?.name ?? '—'}</span>
            )}
            <span className="block text-xs text-slate-500">
              {b.scope === 'room'
                ? `${b.room?.kind === 'equipment' ? 'Equipo' : 'Sala'}${b.branch ? ` · ${b.branch.name}` : ''}`
                : b.scope === 'branch' || !b.professional
                ? 'Toda la sede'
                : <ProfessionalLink id={b.professional.id}>Ver la página de {b.professional.display_name}</ProfessionalLink>}
            </span>
          </div>
        </div>
      ),
    },
    {
      header: 'Motivo',
      cell: (b) => (
        <div key={`reason-${b.id}`}>
          <span className="block text-sm text-slate-700">{b.reason || '—'}</span>
          {b.repeat_label && <span data-repeat-label className="block text-[11px] text-slate-500">{b.repeat_label}</span>}
          <span className={`inline-block mt-1 px-2 py-0.5 text-[11px] rounded-full font-medium ${KIND_STYLES[b.kind] ?? KIND_STYLES.other}`}>{b.kind_label}</span>
          {b.created_by_name && <span className="block mt-1 text-[11px] text-slate-500" data-created-by>Registrado por {b.created_by_name}</span>}
        </div>
      ),
    },
    {
      header: 'Cuándo',
      cell: (b) => (
        <div key={`when-${b.id}`}>
          <span className="block text-sm font-semibold text-slate-800 first-letter:uppercase">{rangeLabel(b)}</span>
          <span className="block text-xs text-slate-500">{durationLabel(b)}</span>
        </div>
      ),
    },
    {
      header: 'Estado',
      cell: (b) => (
        <Badge key={`state-${b.id}`} tone={STATE_LABELS[b.state].badge} nowrap>
          {STATE_LABELS[b.state].label}
        </Badge>
      ),
    },
    {
      header: 'Citas dentro',
      cell: (b) => b.affected_count > 0 ? (
        <button
          key={`affected-${b.id}`}
          type="button"
          data-review={b.id}
          onClick={() => openReview(b.id)}
          title="Ver las citas que quedaron dentro"
          className="inline-flex items-center gap-1.5 px-2.5 py-1 text-xs font-semibold rounded-full bg-amber-50 text-amber-700 hover:bg-amber-100 transition-colors"
        >
          <AlertTriangle size={13} /> {b.affected_count} por resolver
        </button>
      ) : (
        <span key={`affected-${b.id}`} className="text-sm text-slate-500">Ninguna</span>
      ),
    },
    {
      header: 'Acciones',
      cell: (b) => b.can_manage ? (
        <div key={`actions-${b.id}`} className="flex items-center gap-1">
          <Can permission="blocks.edit" what="editar bloqueos"><button
            onClick={() => { setEditing(b); setFormOpen(true); }}
            title="Editar"
            className="p-1.5 text-slate-500 hover:text-brand-ink hover:bg-slate-100 rounded-lg transition-colors"
          >
            <Edit2 size={16} />
          </button></Can>
          <Can permission="blocks.delete" what="eliminar bloqueos"><button
            data-delete={b.id}
            onClick={() => { setDeleteError(''); setDeleteSeries(false); setDeleting(b); }}
            title="Eliminar"
            className="p-1.5 text-slate-500 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors"
          >
            <Trash2 size={16} />
          </button></Can>
        </div>
      ) : (
        <span key={`actions-${b.id}`} className="text-sm text-slate-300">—</span>
      ),
    },
  ];

  const deletingWho = deleting?.professional?.display_name ?? deleting?.room?.name ?? deleting?.branch?.name ?? '';

  if (period === HOLIDAYS_TAB) {
    return (
      <HolidaysTable tabs={tabs} activeTab={period} onTabChange={changeTab} branches={options?.branches ?? []} onCount={setHolidayCount} />
    );
  }

  return (
    <div className="space-y-6 mb-8">
      <div className="mb-6">
        <DataTable<Block>
          title="Bloqueos y ausencias"
          primaryActionLabel="Nuevo bloqueo"
          onPrimaryAction={() => { setEditing(null); setFormOpen(true); }} primaryPermission="blocks.create"
          tabs={tabs}
          activeTab={period}
          onTabChange={changeTab}
          searchTerm={searchTerm}
          onSearchChange={setSearchTerm}
          filterConfigs={filterConfigs}
          filterValues={filters}
          onFilterChange={handleFilterChange}
          columns={columns}
          exportTitle="Bloqueos"
          exportScreen="blocks"
          exportColumns={exportColumns}
          dateFilters={[
            { id: 'when', label: 'Cuándo', future: true, value: (b) => b.starts_at, end: (b) => b.ends_at, onRange: setPastRange, clearOnTab: true },
          ]}
          sortOptions={[
            { id: 'starts_at', label: 'Inicio', type: 'date', value: (b) => b.starts_at },
            { id: 'ends_at', label: 'Fin', type: 'date', value: (b) => b.ends_at },
            { id: 'target', label: 'A quién aplica', value: (b) => b.professional?.display_name ?? b.branch?.name },
            { id: 'kind', label: 'Motivo', value: (b) => b.kind_label },
            { id: 'affected', label: 'Citas dentro', type: 'number', value: (b) => b.affected_count },
          ]}
          data={rows}
          getItemKey={(b) => b.id}
          entityLabel={rows.length === 1 ? 'bloqueo' : 'bloqueos'}
          metricCards={metricCards}
        />
      </div>

      <FormBlock
        isOpen={formOpen}
        onClose={() => setFormOpen(false)}
        initialData={editing}
        options={options}
        onSaved={load}
      />

      <FormDrawer
        isOpen={Boolean(reviewing) && !appointmentOpen}
        onClose={() => { setReviewing(null); setNotifyResult(null); setResolveResult(null); }}
        title={`Citas dentro del bloqueo: ${reviewing?.professional?.display_name ?? reviewing?.room?.name ?? reviewing?.branch?.name ?? ''}`}
        subtitle={reviewing ? `${reviewing.reason ?? reviewing.kind_label} · ${rangeLabel(reviewing)}${reviewing.created_by_name ? ` · Registrado por ${reviewing.created_by_name}` : ''}` : ''}
        icon={<AlertTriangle size={20} />}
      >
        {reviewing && (
          <div className="space-y-4" data-review-panel>
            <ResolveResult result={resolveResult} />
            {reviewLoading ? (
              <p className="text-sm text-slate-500">Actualizando...</p>
            ) : (reviewing.affected ?? []).length === 0 ? (
              <p className="text-sm text-emerald-700 bg-emerald-50 border border-emerald-100 rounded-lg px-3 py-2">
                Ya no quedan citas dentro de este bloqueo.
              </p>
            ) : (
              <>
                <p className="text-sm text-slate-600">
                  Estas citas siguen en la agenda aunque el horario esté bloqueado. Muévelas o cancélalas todas juntas, o abre cada una.
                </p>
                <ResolveAffected
                  key={reviewing.id}
                  ids={(reviewing.affected ?? []).map((a) => a.id)}
                  defaultDate={timeOf(reviewing.ends_at) === '00:00' ? dateOf(reviewing.ends_at) : addDays(dateOf(reviewing.ends_at), 1)}
                  onDone={refresh}
                  onResult={setResolveResult}
                />
                <div className="flex flex-wrap items-center gap-3">
                  <Can permission="blocks.edit" what={`avisar a ${vocab.pick('client', 'los', 'las')} ${suggestPlural(vocab.client).toLowerCase()}`}><button
                    type="button"
                    data-notify-customers
                    disabled={notifyBusy}
                    onClick={notifyCustomers}
                    className="inline-flex items-center gap-1.5 px-3.5 py-2 text-sm font-medium bg-white border border-slate-200 rounded-lg text-slate-700 hover:bg-slate-50 transition-colors disabled:opacity-50"
                  >
                    <Send size={15} /> {notifyBusy ? 'Avisando...' : `Avisar a ${vocab.pick('client', 'los', 'las')} ${suggestPlural(vocab.client).toLowerCase()}`}
                  </button></Can>
                  <span className="text-xs text-slate-500">Les llega un mensaje de que hay que mover su cita.</span>
                </div>
                {notifyResult && (
                  <p data-notify-result className={`text-sm rounded-lg px-3 py-2 border ${notifyResult.ok ? 'text-emerald-700 bg-emerald-50 border-emerald-100' : 'text-amber-800 bg-amber-50 border-amber-200'}`}>{notifyResult.text}</p>
                )}
                <ul className="border border-slate-200 rounded-xl divide-y divide-slate-100">
                  {(reviewing.affected ?? []).map((a) => (
                    <li key={a.id}>
                      <button
                        type="button"
                        data-open-appointment={a.id}
                        onClick={() => openDetail(a.id)}
                        className="w-full flex items-center justify-between gap-3 px-4 py-3 text-left hover:bg-slate-50 transition-colors"
                      >
                        <span>
                          <span className="block text-sm font-semibold text-slate-800">
                            <span className="font-mono text-brand-ink">{a.code}</span> · {a.customer ?? '—'}{a.package && <span data-affected-package className="ml-1.5 px-1.5 py-0.5 text-[10px] font-bold rounded bg-brand-soft/25 text-brand-ink">Paquete {a.package}</span>}
                          </span>
                          <span className="block text-xs text-slate-500">
                            {formatDateTime(a.starts_at)} · {a.service}{a.professional ? ` · ${a.professional}` : ''}
                          </span>
                        </span>
                        <span className="flex items-center gap-2 shrink-0">
                          <Badge tone={statusStyle(a.status).badge} nowrap>{a.status_name}</Badge>
                          <ChevronRight size={16} className="text-slate-500" />
                        </span>
                      </button>
                    </li>
                  ))}
                </ul>
              </>
            )}
          </div>
        )}
      </FormDrawer>

      {panels}

      <AppModal
        isOpen={Boolean(deleting)}
        variant="danger"
        title="Eliminar bloqueo"
        message={
          <>
            <p>
              Se eliminará <strong>{deleting?.reason || deleting?.kind_label}</strong> de <strong>{deletingWho}</strong>
              {deleting ? ` (${rangeLabel(deleting).toLowerCase()})` : ''}. Ese horario volverá a estar disponible para agendar.
            </p>
            {deleting?.series_id && (
              <label className="mt-3 flex items-center justify-between gap-3 px-3 py-2 border border-slate-200 rounded-lg cursor-pointer" data-delete-series>
                <span className="text-sm text-slate-700">Eliminar también las fechas siguientes ({deleting.repeat_label ?? 'se repite'})</span>
                <Switch checked={deleteSeries} onChange={setDeleteSeries} label="Eliminar también las fechas siguientes" />
              </label>
            )}
            {deleteError && <p role="alert" className="mt-2 text-red-600">{deleteError}</p>}
          </>
        }
        confirmText="Sí, eliminar"
        cancelText="No, mantenerlo"
        isLoading={deleteBusy}
        onConfirm={confirmDelete}
        onClose={() => setDeleting(null)}
      />
    </div>
  );
}
