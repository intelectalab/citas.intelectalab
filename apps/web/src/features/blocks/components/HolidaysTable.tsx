'use client';

import Badge from '@/app/components/common/Badge';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { useCallback, useEffect, useState } from 'react';
import { AlertTriangle, CalendarClock, CalendarDays, ChevronRight, DoorOpen, Edit2, PartyPopper, Trash2 } from 'lucide-react';
import { DataTable, type Column, type ExportColumn, type FilterConfig, type MetricCardItem, type TabOption } from '@/app/components/ui/table/DataTable';
import styles from '@/app/components/ui/table/DataTable.module.css';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { api } from '@/lib/axios';
import { useAppointmentPanels } from '@/features/appointments/components/useAppointmentPanels';
import { addDays, apiError, formatDate, formatDateTime, statusStyle } from '@/features/appointments/appointments';
import ResolveAffected, { ResolveResult, type ResolveOutcome } from './ResolveAffected';
import FormHoliday from './FormHoliday';
import { holidayDueLabel, type Holiday } from '../blocks';
import type { SedesSchemas } from '@/types/panel';

interface HolidaysTableProps {
  tabs: TabOption[];
  activeTab: string;
  onTabChange: (id: string) => void;
  branches: { id: string; name: string }[];
  onCount: (count: number) => void;
}

const CARDS: { id: string; title: string; match: (h: Holiday) => boolean; icon: React.ReactNode; color: string; active: string; hover: string }[] = [
  { id: 'soon', title: 'En los próximos 30 días', match: (h) => h.days_left >= 0 && h.days_left <= 30, icon: <CalendarClock size={18} />, color: 'text-sky-600', active: 'border-sky-500 ring-2 ring-sky-500/20', hover: 'hover:border-sky-300' },
  { id: 'affected', title: 'Con citas ese día', match: (h) => h.affected_count > 0, icon: <AlertTriangle size={18} />, color: 'text-amber-600', active: 'border-amber-500 ring-2 ring-amber-500/20', hover: 'hover:border-amber-300' },
  { id: 'open', title: 'Se atiende igual', match: (h) => !h.closed, icon: <DoorOpen size={18} />, color: 'text-emerald-600', active: 'border-emerald-500 ring-2 ring-emerald-500/20', hover: 'hover:border-emerald-300' },
];

const normalize = (value: string) => value.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

export default function HolidaysTable({ tabs, activeTab, onTabChange, branches, onCount }: HolidaysTableProps) {
  const [holidays, setHolidays] = useState<Holiday[]>([]);
  const [years, setYears] = useState<number[]>([]);
  const [missing, setMissing] = useState<number[]>([]);
  const [canManage, setCanManage] = useState(false);
  const [searchTerm, setSearchTerm] = useState('');
  const [filters, setFilters] = useState<Record<string, any>>({ year: '' });
  const [activeCard, setActiveCard] = useState('');

  const [formOpen, setFormOpen] = useState(false);
  const [editing, setEditing] = useState<Holiday | null>(null);
  const [deleting, setDeleting] = useState<Holiday | null>(null);
  const [bulkDeleting, setBulkDeleting] = useState<{ rows: Holiday[]; clear: () => void } | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [reviewing, setReviewing] = useState<Holiday | null>(null);
  const [resolveResult, setResolveResult] = useState<ResolveOutcome | null>(null);

  const year = filters.year ? Number(filters.year) : null;

  const load = useCallback(() => {
    api.get<SedesSchemas['HolidayList']>('/holidays', { params: year ? { year } : {} })
      .then((res) => {
        const list: Holiday[] = res.data.holidays ?? [];
        setHolidays(list);
        setYears(res.data.years ?? []);
        setMissing(res.data.missing ?? []);
        setCanManage(Boolean(res.data.can_manage));
        if (!year) onCount(list.length);
      })
      .catch((err) => { console.error('Error al cargar feriados:', err); setHolidays([]); });
  }, [year, onCount]);

  const openReview = useCallback((id: string) => {
    api.get<SedesSchemas['Holiday']>(`/holidays/${id}`)
      .then((res) => setReviewing(res.data))
      .catch(() => setReviewing(null));
  }, []);

  const reviewingId = reviewing?.id;
  const refresh = useCallback(() => {
    load();
    if (reviewingId) openReview(reviewingId);
  }, [load, openReview, reviewingId]);

  const { openDetail, panels, isOpen: appointmentOpen } = useAppointmentPanels(refresh);

  useEffect(() => { load(); }, [load]);

  const loadNational = async (target: number) => {
    try {
      setBusy(true);
      setError('');
      const res = await api.post<SedesSchemas['NationalHolidaysLoaded']>('/holidays/national', { year: target });
      setNotice(res.data.message ?? '');
      load();
    } catch (err) {
      setError(apiError(err, 'No se pudieron cargar los feriados nacionales.'));
    } finally {
      setBusy(false);
    }
  };

  const confirmDelete = async () => {
    if (!deleting) return;

    try {
      setBusy(true);
      setError('');
      await api.delete(`/holidays/${deleting.id}`);
      setDeleting(null);
      load();
    } catch (err) {
      setError(apiError(err, 'No se pudo eliminar el feriado.'));
      setDeleting(null);
    } finally {
      setBusy(false);
    }
  };

  const confirmBulkDelete = async () => {
    if (!bulkDeleting) return;

    try {
      setBusy(true);
      setError('');
      const res = await api.post<SedesSchemas['HolidaysDeleted']>('/holidays/bulk-delete', { ids: bulkDeleting.rows.map((h) => h.id) });
      setNotice(res.data.message ?? '');
      bulkDeleting.clear();
      load();
    } catch (err) {
      setError(apiError(err, 'No se pudieron eliminar los feriados.'));
    } finally {
      setBusy(false);
      setBulkDeleting(null);
    }
  };

  const card = CARDS.find((c) => c.id === activeCard);
  const term = normalize(searchTerm.trim());
  const rows = holidays.filter((h) =>
    (!card || card.match(h)) && (!term || normalize(`${h.name} ${h.branch?.name ?? 'todas las sedes'}`).includes(term)),
  );

  const metricCards: MetricCardItem[] = [
    {
      title: year ? `Feriados de ${year}` : 'Feriados que vienen',
      value: holidays.length,
      icon: <PartyPopper size={18} />,
      iconColorClass: 'text-slate-500',
      borderColorClass: !activeCard ? 'border-slate-400 ring-2 ring-slate-400/20' : 'hover:border-slate-300',
      onClick: () => setActiveCard(''),
    },
    ...CARDS.map((item) => ({
      title: item.title,
      value: holidays.filter(item.match).length,
      icon: item.icon,
      iconColorClass: item.color,
      borderColorClass: activeCard === item.id ? item.active : item.hover,
      onClick: () => setActiveCard((current) => (current === item.id ? '' : item.id)),
    })),
  ];

  const filterConfigs: FilterConfig[] = [
    { id: 'year', label: 'Año completo', type: 'select', options: years.map((y) => ({ label: String(y), value: String(y) })) },
  ];

  const exportColumns: ExportColumn<Holiday>[] = [
    { header: 'Fecha', type: 'date', value: (h) => h.date },
    { header: 'Cuánto falta', value: (h) => holidayDueLabel(h.days_left) },
    { header: 'Feriado', value: (h) => h.name },
    ...(branches.length > 1 ? [{ header: 'Sedes', value: (h: Holiday) => h.branch?.name ?? 'Todas las sedes' }] : []),
    { header: 'Ese día', value: (h) => (!h.closed ? 'Se atiende' : h.open_from ? `Solo de ${h.open_from} a ${h.open_until}` : 'La sede cierra') },
    { header: 'Citas ese día', type: 'number', value: (h) => h.affected_count },
  ];

  const columns: Column<Holiday>[] = [
    {
      header: 'Fecha',
      cell: (h) => (
        <div key={`date-${h.id}`} className="flex items-center gap-3">
          <span className="p-2 rounded-lg shrink-0 bg-rose-50 text-rose-700"><CalendarDays size={16} /></span>
          <div>
            <span className="block text-sm font-semibold text-slate-800 first-letter:uppercase">
              {formatDate(h.date, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })}
            </span>
            <span className={`block text-xs ${h.days_left < 0 ? 'text-slate-500' : h.days_left <= 7 ? 'font-semibold text-amber-700' : 'text-slate-500'}`}>
              {holidayDueLabel(h.days_left)}
            </span>
          </div>
        </div>
      ),
    },
    {
      header: 'Feriado',
      cell: (h) => h.can_manage ? (
        <button
          key={`name-${h.id}`}
          type="button"
          data-edit={h.id}
          onClick={() => { setEditing(h); setFormOpen(true); }}
          className={`${styles.customerName} hover:text-brand-accent transition-colors text-left`}
        >
          {h.name}
        </button>
      ) : <span key={`name-${h.id}`} className={styles.customerName}>{h.name}</span>,
    },
    ...(branches.length > 1 ? [{
      header: 'Sedes',
      cell: (h: Holiday) => <span key={`branch-${h.id}`} className="text-sm text-slate-700">{h.branch?.name ?? 'Todas las sedes'}</span>,
    }] : []),
    {
      header: 'Ese día',
      cell: (h) => (
        <Badge key={`closed-${h.id}`} data-closed={h.closed} tone={h.closed ? 'bg-rose-50 text-rose-700' : 'bg-emerald-50 text-emerald-700'} nowrap>
          {!h.closed ? 'Se atiende' : h.open_from ? `Solo de ${h.open_from} a ${h.open_until}` : 'La sede cierra'}
        </Badge>
      ),
    },
    {
      header: 'Citas ese día',
      cell: (h) => h.affected_count > 0 ? (
        <button
          key={`affected-${h.id}`}
          type="button"
          data-review={h.id}
          onClick={() => openReview(h.id)}
          title="Ver las citas agendadas ese día"
          className="inline-flex items-center gap-1.5 px-2.5 py-1 text-xs font-semibold rounded-full bg-amber-50 text-amber-700 hover:bg-amber-100 transition-colors"
        >
          <AlertTriangle size={13} /> {h.affected_count} por resolver
        </button>
      ) : <span key={`affected-${h.id}`} className="text-sm text-slate-500">{h.closed ? 'Ninguna' : '—'}</span>,
    },
    {
      header: 'Acciones',
      cell: (h) => h.can_manage ? (
        <div key={`actions-${h.id}`} className="flex items-center gap-1">
          <button onClick={() => { setEditing(h); setFormOpen(true); }} title="Editar" className="p-1.5 text-slate-500 hover:text-brand-ink hover:bg-slate-100 rounded-lg transition-colors">
            <Edit2 size={16} />
          </button>
          <button data-delete={h.id} onClick={() => setDeleting(h)} title="Eliminar" className="p-1.5 text-slate-500 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors">
            <Trash2 size={16} />
          </button>
        </div>
      ) : <span key={`actions-${h.id}`} className="text-sm text-slate-300">—</span>,
    },
  ];

  return (
    <div className="space-y-6 mb-8">
      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />

      {canManage && missing.length > 0 && (
        <div className="flex flex-wrap items-center justify-between gap-3 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3" data-missing>
          <p className="text-sm text-amber-800">
            Aún no tienes los feriados nacionales de {missing.join(' ni de ')}. Sin ellos, la agenda ofrece horarios esos días.
          </p>
          <div className="flex gap-2">
            {missing.map((target) => (
              <button
                key={target}
                type="button"
                data-load-national={target}
                disabled={busy}
                onClick={() => loadNational(target)}
                className="px-3.5 py-2 text-sm font-medium bg-white border border-amber-300 rounded-lg text-amber-800 hover:bg-amber-100 transition-colors disabled:opacity-50"
              >
                Cargar los de {target}
              </button>
            ))}
          </div>
        </div>
      )}

      <div className="mb-6">
        <DataTable<Holiday>
          title="Bloqueos y ausencias"
          primaryActionLabel="Agregar feriado"
          onPrimaryAction={canManage ? () => { setEditing(null); setFormOpen(true); } : undefined}
          tabs={tabs}
          activeTab={activeTab}
          onTabChange={onTabChange}
          searchTerm={searchTerm}
          onSearchChange={setSearchTerm}
          filterConfigs={filterConfigs}
          filterValues={filters}
          onFilterChange={(id, value) => { setFilters((current) => ({ ...current, [id]: value })); setActiveCard(''); }}
          columns={columns}
          exportTitle="Feriados"
          exportScreen="holidays"
          exportColumns={exportColumns}
          dateFilters={[
            { id: 'date', label: 'Fecha', future: true, value: (h) => h.date },
          ]}
          sortOptions={[
            { id: 'date', label: 'Fecha', type: 'date', value: (h) => h.date },
            { id: 'name', label: 'Feriado', value: (h) => h.name },
            { id: 'branch', label: 'Sede', value: (h) => h.branch?.name },
            { id: 'affected', label: 'Citas ese día', type: 'number', value: (h) => h.affected_count },
          ]}
          data={rows}
          getItemKey={(h) => h.id}
          entityLabel="feriados"
          metricCards={metricCards}
          selectionActions={canManage ? (selected, clear) => (
            <button
              type="button"
              data-bulk-delete
              onClick={() => setBulkDeleting({ rows: selected.filter((h) => h.can_manage), clear })}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg border border-red-200 text-red-700 hover:bg-red-50 transition-colors"
            >
              <Trash2 size={14} /> Eliminar {selected.length === 1 ? 'el feriado elegido' : `los ${selected.length} feriados elegidos`}
            </button>
          ) : undefined}
        />
      </div>

      <FormHoliday isOpen={formOpen} onClose={() => setFormOpen(false)} initialData={editing} branches={branches} onSaved={load} />

      <FormDrawer
        isOpen={Boolean(reviewing) && !appointmentOpen}
        onClose={() => { setReviewing(null); setResolveResult(null); }}
        title={`Citas el feriado: ${reviewing?.name ?? ''}`}
        subtitle={reviewing ? formatDate(reviewing.date) : ''}
        icon={<AlertTriangle size={20} />}
      >
        {reviewing && (
          <div className="space-y-4" data-review-panel>
            <ResolveResult result={resolveResult} />
            {(reviewing.affected ?? []).length === 0 ? (
              <p className="text-sm text-emerald-700 bg-emerald-50 border border-emerald-100 rounded-lg px-3 py-2">
                {reviewing.open_from ? `Ya no quedan citas fuera del horario de ese día (${reviewing.open_from} a ${reviewing.open_until}).` : 'Ya no quedan citas agendadas ese día.'}
              </p>
            ) : (
              <>
                <p className="text-sm text-slate-600">
                  {reviewing.open_from
                    ? `Estas citas caen fuera del horario de ese día (solo se atiende de ${reviewing.open_from} a ${reviewing.open_until}).`
                    : 'Estas citas siguen en la agenda aunque ese día la sede cierra.'} Muévelas o cancélalas todas juntas, o abre cada una.
                </p>
                <ResolveAffected key={reviewing.id} ids={(reviewing.affected ?? []).map((a) => a.id)} defaultDate={addDays(reviewing.date, 1)} onDone={refresh} onResult={setResolveResult} />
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
        title="Eliminar feriado"
        message={`Se eliminará "${deleting?.name ?? ''}" (${deleting ? formatDate(deleting.date) : ''}). Ese día la agenda volverá a ofrecer horarios.`}
        confirmText="Sí, eliminar"
        cancelText="No, mantenerlo"
        isLoading={busy}
        onConfirm={confirmDelete}
        onClose={() => setDeleting(null)}
      />

      <AppModal
        isOpen={Boolean(bulkDeleting)}
        variant="danger"
        title="Eliminar feriados"
        message={`Se eliminarán ${bulkDeleting?.rows.length ?? 0} ${bulkDeleting?.rows.length === 1 ? 'feriado' : 'feriados'}. Si alguno es de una fecha que aún no pasa, ese día la agenda volverá a ofrecer horarios.`}
        confirmText="Sí, eliminar"
        cancelText="No, mantenerlos"
        isLoading={busy}
        onConfirm={confirmBulkDelete}
        onClose={() => setBulkDeleting(null)}
      />
    </div>
  );
}
