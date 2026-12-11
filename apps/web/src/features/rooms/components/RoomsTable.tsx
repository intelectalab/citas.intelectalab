'use client';

import Badge from '@/app/components/common/Badge';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { DoorOpen, Edit2, Layers, PowerOff, Trash2, Wrench } from 'lucide-react';
import { DataTable, type Column, type ExportColumn, type FilterConfig, type MetricCardItem } from '@/app/components/ui/table/DataTable';
import styles from '@/app/components/ui/table/DataTable.module.css';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { api } from '@/lib/axios';
import { addDays, apiError, dateOf, formatDate, formatDateTime, timeOf } from '@/features/appointments/appointments';
import { useAuth } from '@/hooks/useAuth';
import FormBlock from '@/features/blocks/components/FormBlock';
import type { Block, BlockOptions } from '@/features/blocks/blocks';
import FormRoom from './FormRoom';
import RoomMaintenance from './RoomMaintenance';
import type { Room } from '@/features/branches/branches';

import type { SedesSchemas } from '@/types/panel';
export type RoomRow = SedesSchemas['RoomRow'];

type RoomList = SedesSchemas['RoomList'];

const KIND_LABELS: Record<RoomRow['kind'], string> = { room: 'Sala', equipment: 'Equipo' };

const VIEWS = [
  { id: 'all', label: 'Todos' },
  { id: 'room', label: 'Salas' },
  { id: 'equipment', label: 'Equipos' },
];

const normalize = (text: string) => text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
const iconButton = 'p-1.5 text-slate-500 rounded-lg transition-colors';

const untilLabel = (local: string): string =>
  timeOf(local) === '00:00' ? `el ${formatDate(addDays(dateOf(local), -1), { day: '2-digit', month: 'short', year: 'numeric' })}` : formatDateTime(local);

export default function RoomsTable() {
  const [list, setList] = useState<RoomList | null>(null);
  const [view, setView] = useState('all');
  const [searchTerm, setSearchTerm] = useState('');
  const [filters, setFilters] = useState<Record<string, string>>({ branch_id: '', status: '' });
  const [activeCard, setActiveCard] = useState('');
  const [formOpen, setFormOpen] = useState(false);
  const [editing, setEditing] = useState<RoomRow | null>(null);
  const [deleting, setDeleting] = useState<RoomRow | null>(null);
  const [servicing, setServicing] = useState<RoomRow | null>(null);
  const { can } = useAuth();
  const canBlock = can('blocks.create');
  const [blockOptions, setBlockOptions] = useState<BlockOptions | null>(null);
  const [blockFor, setBlockFor] = useState<{ room: RoomRow; block: Block | null } | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = useCallback(() => {
    api.get<SedesSchemas['RoomList']>('/rooms')
      .then((res) => { setList(res.data); setError(''); })
      .catch((err) => setError(apiError(err, 'No se pudieron cargar las salas y equipos.')));
  }, []);

  useEffect(() => { load(); }, [load]);

  const openMaintenance = async (room: RoomRow) => {
    setError('');
    setNotice('');
    if (room.maintenance_reason) {
      setServicing(room);
      return;
    }
    try {
      const options = blockOptions ?? (await api.get<SedesSchemas['BlockOptions']>('/availability-blocks/options')).data;
      setBlockOptions(options);
      const current = room.block_now ? (await api.get<Block>(`/availability-blocks/${room.block_now.id}`)).data : null;
      setBlockFor({ room, block: current });
    } catch (err) {
      setError(apiError(err, 'No se pudo abrir el mantenimiento.'));
    }
  };

  const rooms = list?.rooms ?? [];
  const statusOf = (room: RoomRow) => room.effective_status ?? room.status;
  const canManage = Boolean(list?.can_manage);
  const canCreate = can('rooms.create');
  const canDelete = can('rooms.delete');
  const term = normalize(searchTerm.trim());

  const rows = rooms.filter((room) =>
    (view === 'all' || room.kind === view) &&
    (!filters.branch_id || room.branch_id === filters.branch_id) &&
    (!filters.status || statusOf(room) === filters.status) &&
    (activeCard !== 'inactive' || statusOf(room) === 'inactive') &&
    (!term || normalize(`${room.name} ${room.description ?? ''} ${room.branch_name ?? ''} ${room.parent_name ?? ''}`).includes(term)),
  );

  const remove = async () => {
    if (!deleting) return;

    try {
      setBusy(true);
      setError('');
      const res = await api.delete<SedesSchemas['RoomDeleted']>(`/rooms/${deleting.id}`);
      setNotice(res.data?.deactivated ? `${deleting.name} tiene citas registradas: se desactivó en lugar de eliminarse.` : `${deleting.name} se eliminó.`);
      load();
    } catch (err) {
      setError(apiError(err, 'No se pudo eliminar.'));
    } finally {
      setBusy(false);
      setDeleting(null);
    }
  };

  const branchOptions = [...new Map(rooms.map((r) => [r.branch_id, r.branch_name ?? 'Sede'])).entries()].map(([value, label]) => ({ value, label }));

  const filterConfigs: FilterConfig[] = [
    ...(branchOptions.length > 1 ? [{ id: 'branch_id', label: 'Sede', type: 'select' as const, options: branchOptions }] : []),
    { id: 'status', label: 'Estado', type: 'select', options: [{ label: 'En uso', value: 'active' }, { label: 'Fuera de uso', value: 'inactive' }] },
  ];

  const metricCards: MetricCardItem[] = [
    {
      title: 'Salas en uso',
      value: rooms.filter((r) => r.kind === 'room' && statusOf(r) === 'active').length,
      icon: <DoorOpen size={18} />,
      iconColorClass: 'text-brand-accent',
      borderColorClass: view === 'room' && !activeCard ? 'border-brand-accent ring-2 ring-brand-accent/20' : 'hover:border-slate-300',
      onClick: () => { setActiveCard(''); setView(view === 'room' ? 'all' : 'room'); },
    },
    {
      title: 'Equipos en uso',
      value: rooms.filter((r) => r.kind === 'equipment' && statusOf(r) === 'active').length,
      icon: <Wrench size={18} />,
      iconColorClass: 'text-violet-600',
      borderColorClass: view === 'equipment' && !activeCard ? 'border-violet-500 ring-2 ring-violet-500/20' : 'hover:border-slate-300',
      onClick: () => { setActiveCard(''); setView(view === 'equipment' ? 'all' : 'equipment'); },
    },
    {
      title: 'Fuera de uso',
      value: rooms.filter((r) => statusOf(r) === 'inactive').length,
      icon: <PowerOff size={18} />,
      iconColorClass: 'text-rose-600',
      borderColorClass: activeCard === 'inactive' ? 'border-rose-500 ring-2 ring-rose-500/20' : 'hover:border-slate-300',
      onClick: () => setActiveCard(activeCard === 'inactive' ? '' : 'inactive'),
    },
  ];

  const exportColumns: ExportColumn<RoomRow>[] = [
    { header: 'Nombre', value: (r) => r.name },
    { header: 'Tipo', value: (r) => r.type_label ?? KIND_LABELS[r.kind] },
    { header: 'Descripción', value: (r) => r.description ?? '' },
    ...(list?.links_equipment ? [{ header: 'Está en', value: (r: RoomRow) => r.parent_name ?? '' }] : []),
    { header: 'Sede', value: (r) => r.branch_name ?? '' },
    { header: 'Capacidad', type: 'number', value: (r) => r.capacity ?? 1 },
    { header: 'Servicios que la usan', value: (r) => (r.services ?? []).join(', ') },
    { header: 'Uso hoy (min)', type: 'number', value: (r) => r.minutes_today ?? 0 },
    { header: 'Estado', value: (r) => (r.maintenance_reason ? `En mantenimiento: ${r.maintenance_reason}` : r.block_now ? `En mantenimiento hasta ${untilLabel(r.block_now.ends_at)}${r.block_now.reason ? `: ${r.block_now.reason}` : ''}` : statusOf(r) === 'active' ? 'En uso' : 'Fuera de uso') },
    { header: 'Equipos fuera de uso', value: (r) => (r.down_equipment ?? []).join(', ') },
    { header: 'Registrado', type: 'date', value: (r) => r.created_at },
  ];

  const columns: Column<RoomRow>[] = [
    {
      header: 'Sala o equipo',
      cell: (room) => (
        <div key={`name-${room.id}`} className="flex items-center gap-3">
          <span className={`p-2 rounded-lg shrink-0 ${room.kind === 'equipment' ? 'bg-violet-50 text-violet-600' : 'bg-brand-soft/20 text-brand-ink'}`}>
            {room.kind === 'equipment' ? <Wrench size={16} /> : <DoorOpen size={16} />}
          </span>
          <div>
            {canManage ? (
              <button type="button" data-edit={room.id} onClick={() => { setEditing(room); setFormOpen(true); }} className={`${styles.customerName} hover:text-brand-accent transition-colors text-left`}>
                {room.name}
              </button>
            ) : (
              <span className={styles.customerName}>{room.name}</span>
            )}
            <span className="block text-xs text-slate-500">
              {room.parent_name ? `En ${room.parent_name}${room.description ? ' · ' : ''}` : ''}{room.description || (room.parent_name ? '' : 'Sin descripción')}
            </span>
          </div>
        </div>
      ),
    },
    {
      header: 'Tipo',
      cell: (room) => (
        <Badge key={`kind-${room.id}`} tone={room.kind === 'equipment' ? 'bg-violet-50 text-violet-700' : 'bg-brand-soft/20 text-brand-ink'}>
          {room.type_label ?? KIND_LABELS[room.kind]}
        </Badge>
      ),
    },
    {
      header: 'Sede',
      cell: (room) => (
        <Link key={`branch-${room.id}`} href={`/branches/${room.branch_id}`} className="text-sm text-slate-700 hover:text-brand-accent hover:underline underline-offset-2 transition-colors">
          {room.branch_name ?? '—'}
        </Link>
      ),
    },
    {
      header: 'Capacidad',
      cell: (room) => <span key={`capacity-${room.id}`} className="text-sm font-semibold text-slate-700" data-capacity={room.capacity ?? 1}>{room.capacity ?? 1}</span>,
    },
    {
      header: 'Servicios que la usan',
      cell: (room) => (
        <span key={`services-${room.id}`} className="block max-w-[14rem] text-xs text-slate-600" data-room-services>
          {room.services?.length ? room.services.join(', ') : '—'}
        </span>
      ),
    },
    {
      header: 'Uso hoy',
      cell: (room) => <span key={`use-${room.id}`} className="text-sm text-slate-700 whitespace-nowrap" data-minutes-today={room.minutes_today ?? 0}>{room.minutes_today ?? 0} min</span>,
    },
    {
      header: 'Estado',
      cell: (room) => (
        <div key={`status-${room.id}`}>
          <Badge data-status={statusOf(room)} tone={room.maintenance_reason || room.block_now ? 'bg-amber-50 text-amber-700' : statusOf(room) === 'active' ? 'bg-emerald-50 text-emerald-600' : 'bg-rose-50 text-rose-600'} nowrap>
            {room.maintenance_reason || room.block_now ? 'En mantenimiento' : statusOf(room) === 'active' ? 'En uso' : 'Fuera de uso'}
          </Badge>
          {room.maintenance_reason && <span className="block mt-1.5 text-[11px] text-amber-700">{room.maintenance_reason}</span>}
          {!room.maintenance_reason && room.block_now && (
            <span data-block-now className="block mt-1.5 text-[11px] text-amber-700">
              Hasta {untilLabel(room.block_now.ends_at)}{room.block_now.reason ? ` · ${room.block_now.reason}` : ''}
            </span>
          )}
          {(room.down_equipment?.length ?? 0) > 0 && (
            <span data-equipment-note className={`block mt-1.5 text-[11px] font-semibold ${room.auto_down ? 'text-rose-600' : 'text-amber-700'}`}>
              {room.auto_down ? 'Por' : 'Observación:'} {room.down_equipment!.join(', ')} fuera de uso
            </span>
          )}
        </div>
      ),
    },
    ...(canManage || canDelete ? [{
      header: 'Acciones',
      cell: (room: RoomRow) => (
        <div key={`actions-${room.id}`} className="flex items-center gap-1">
          {canManage && (room.maintenance_reason || canBlock) && (
            <button type="button" data-maintenance={room.id} title={room.maintenance_reason ? `Terminar el mantenimiento de ${room.name}` : room.block_now ? `Ver o cambiar el mantenimiento de ${room.name}` : `Poner ${room.name} en mantenimiento con fechas`} onClick={() => openMaintenance(room)} className={`inline-flex items-center gap-1 px-2 py-1 text-xs font-semibold rounded-lg transition-colors whitespace-nowrap ${room.maintenance_reason || room.block_now ? 'text-amber-700 hover:bg-amber-50' : 'text-slate-500 hover:text-brand-ink hover:bg-slate-100'}`}>
              <Wrench size={14} /> {room.maintenance_reason ? 'Terminar' : room.block_now ? 'Ver mantenimiento' : 'Mantenimiento'}
            </button>
          )}
          {canManage && (
          <button title={`Editar ${room.name}`} onClick={() => { setEditing(room); setFormOpen(true); }} className={`${iconButton} hover:text-brand-ink hover:bg-slate-100`}>
            <Edit2 size={16} />
          </button>
          )}
          {canDelete && (
          <button data-delete={room.id} title={`Eliminar ${room.name}`} onClick={() => { setError(''); setNotice(''); setDeleting(room); }} className={`${iconButton} hover:text-red-600 hover:bg-red-50`}>
            <Trash2 size={16} />
          </button>
          )}
        </div>
      ),
    }] : []),
  ];

  return (
    <div className="space-y-6 mb-8">
      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />

      <div className="mb-6">
        <DataTable<RoomRow>
          title="Salas y equipos"
          primaryActionLabel="Nueva sala o equipo"
          onPrimaryAction={canCreate ? () => { setError(''); setNotice(''); setEditing(null); setFormOpen(true); } : undefined}
          primaryActionBlocked={canCreate && (list?.branches.length ?? 0) === 0 ? 'Primero necesitas una sucursal activa donde registrarlos.' : undefined}
          tabs={VIEWS.map((v) => ({ id: v.id, label: v.label, count: v.id === 'all' ? rooms.length : rooms.filter((r) => r.kind === v.id).length }))}
          activeTab={view}
          onTabChange={(id) => { setView(id); setActiveCard(''); }}
          searchTerm={searchTerm}
          onSearchChange={setSearchTerm}
          filterConfigs={filterConfigs}
          filterValues={filters}
          onFilterChange={(id, value) => setFilters((current) => ({ ...current, [id]: value }))}
          columns={columns}
          exportTitle="Salas y equipos"
          exportScreen="rooms"
          exportColumns={exportColumns}
          sortOptions={[
            { id: 'name', label: 'Nombre', value: (r) => r.name },
            { id: 'kind', label: 'Tipo', value: (r) => r.type_label ?? KIND_LABELS[r.kind] },
            { id: 'branch', label: 'Sede', value: (r) => r.branch_name },
            { id: 'capacity', label: 'Capacidad', type: 'number', value: (r) => r.capacity ?? 1 },
            { id: 'use', label: 'Uso hoy', type: 'number', value: (r) => r.minutes_today ?? 0 },
            { id: 'status', label: 'Estado', value: (r) => ((r.effective_status ?? r.status) === 'active' ? 'En uso' : 'Fuera de uso') },
            { id: 'created_at', label: 'Fecha de registro', type: 'date', value: (r) => r.created_at },
          ]}
          data={rows}
          getItemKey={(r) => r.id}
          entityLabel={rows.length === 1 ? 'registro' : 'registros'}
          metricCards={metricCards}
        />
      </div>

      {list && rooms.length === 0 && (
        <p className="flex items-center gap-2 text-sm text-slate-500 px-1">
          <Layers size={15} className="text-slate-500" />
          Aún no hay salas ni equipos registrados.{canCreate ? ' Empieza con "Nueva sala o equipo".' : ''}
        </p>
      )}

      <FormRoom
        isOpen={formOpen}
        onClose={() => setFormOpen(false)}
        initialData={editing}
        branches={list?.branches ?? []}
        rooms={list?.links_equipment ? rooms.filter((r) => r.kind === 'room') : []}
        defaultBranchId={filters.branch_id}
        types={list?.types}
        onSaved={load}
      />

      <FormBlock
        isOpen={blockFor !== null}
        onClose={() => setBlockFor(null)}
        initialData={blockFor?.block ?? null}
        options={blockOptions}
        preset={blockFor && !blockFor.block ? { scope: 'room', room_id: blockFor.room.id, branch_id: blockFor.room.branch_id } : null}
        onSaved={() => { const name = blockFor?.room.name ?? ''; setBlockFor(null); setNotice(`Se guardó el mantenimiento de ${name}: en esas fechas no se ofrece al agendar.`); load(); }}
      />

      <RoomMaintenance
        room={servicing}
        onClose={() => setServicing(null)}
        onDone={(message) => { setServicing(null); setNotice(message); load(); }}
      />

      <AppModal
        isOpen={deleting !== null}
        type="confirm"
        variant="danger"
        title={`¿Eliminar ${deleting?.name ?? ''}?`}
        message="Si ya tiene citas registradas no se elimina: queda fuera de uso para conservar su historia."
        confirmText="Sí, eliminar"
        cancelText="Cancelar"
        isLoading={busy}
        onConfirm={remove}
        onClose={() => setDeleting(null)}
      />
    </div>
  );
}
