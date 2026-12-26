'use client';

import Badge from '@/app/components/common/Badge';
import { useState, useEffect, useCallback } from 'react';
import { useServerList } from '@/app/components/ui/table/useServerList';
import { PAGE_SIZE } from '@/app/components/common/Pager';
import Link from 'next/link';
import { User, Pencil, Trash2, Users, Mars, Venus, Phone, MapPin, Eye, FileSpreadsheet, Tag } from 'lucide-react';
import { DataTable, type Column, type ExportColumn, type FilterConfig, type MetricCardItem } from '@/app/components/ui/table/DataTable';
import styles from '@/app/components/ui/table/DataTable.module.css';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import FormCustomer from './FormCustomer';
import { api } from '@/lib/axios';
import { useVocabulary } from '@/hooks/useVocabulary';
import { useAuth } from '@/hooks/useAuth';
import { blockLabel, missesLabel, type OnlineBookingState } from '../onlineBooking';
import CustomerBoard from './CustomerBoard';
import BoardColumnsEditor from './BoardColumnsEditor';
import { stageOf, type BoardInfo } from '../board';
import { apiError } from '@/features/appointments/appointments';
import { useAppointmentPanels } from '@/features/appointments/components/useAppointmentPanels';
import ComposePanel from '@/features/messages/components/ComposePanel';
import type { PickedCustomer } from './CustomerPicker';
import CustomerImport from './CustomerImport';
import SegmentBar from './SegmentBar';
import TagsManager from './TagsManager';
import TagChip, { type CustomerTag } from './TagChip';
import { formatPhone } from '@/lib/phone';
import { formatMoney } from '@/lib/currency';
import { dateOf, formatDate, timeOf } from '@/features/appointments/appointments';
import { SEGMENT_TONES, daysSince, segmentLabel, type CustomerInsights, type SegmentCount } from '../insights';
import Can from '@/app/components/common/Can';

import type { ClientesSchemas, SedesSchemas } from '@/types/panel';
const VIEW_KEY = 'customers.view';

const savedView = (): 'table' | 'board' => {
  try {
    return window.localStorage.getItem(VIEW_KEY) === 'board' ? 'board' : 'table';
  } catch {
    return 'table';
  }
};

type Customer = ClientesSchemas['CustomerRow'];

export default function CustomersTable() {
  const vocab = useVocabulary();
  const clientLower = vocab.client.toLowerCase();
  const { user, can, hasModule } = useAuth();
  const usesDependents = Boolean(user?.tenant?.dependents?.enabled);
  const [activeTab, setActiveTab] = useState('all');
  const [searchTerm, setSearchTerm] = useState('');
  const [filters, setFilters] = useState<Record<string, any>>({ biological_sex: '', tag_id: '', home_branch_id: '', heard_from: '' });
  const [segments, setSegments] = useState<{ total: number; segments: SegmentCount[] } | null>(null);
  const [branches, setBranches] = useState<{ id: string; name: string }[]>([]);
  const currency = user?.tenant?.currency?.code;
  const [tags, setTags] = useState<CustomerTag[]>([]);
  const [heardFrom, setHeardFrom] = useState<string[]>([]);
  const [importing, setImporting] = useState(false);
  const [managingTags, setManagingTags] = useState(false);
  const [writingTo, setWritingTo] = useState<PickedCustomer | null>(null);

  const [showFormModal, setShowFormModal] = useState(false);
  const [editingCustomer, setEditingCustomer] = useState<Customer | null>(null);

  const [modalConfig, setModalConfig] = useState<{
    isOpen: boolean;
    type?: 'confirm' | 'alert';
    variant?: 'default' | 'danger';
    title: string;
    message: string | React.ReactNode;
    confirmText?: string;
    cancelText?: string;
    onConfirm?: () => void;
  }>({
    isOpen: false,
    title: '',
    message: '',
  });
  const [isActionLoading, setIsActionLoading] = useState(false);
  const [view, setView] = useState<'table' | 'board'>('table');
  const [board, setBoard] = useState<BoardInfo | null>(null);
  const [boardError, setBoardError] = useState('');
  const [editingColumns, setEditingColumns] = useState(false);

  const { openNew, panels } = useAppointmentPanels(() => { fetchCustomers(); loadBoard(); });

  const loadBoard = () => {
    api.get<ClientesSchemas['BoardInfo']>('/customer-board')
      .then((res) => { setBoard(res.data); setBoardError(''); })
      .catch(() => setBoardError('No se pudo cargar el tablero.'));
  };

  useEffect(() => {
    const openNew = () => { setEditingCustomer(null); setShowFormModal(true); };
    if (new URLSearchParams(window.location.search).get('nuevo') === '1') {
      window.history.replaceState(null, '', '/customers');
      openNew();
    }
    window.addEventListener('customers:new', openNew);
    return () => window.removeEventListener('customers:new', openNew);
  }, []);

  useEffect(() => {
    setView(savedView());
    loadBoard();
    api.get<ClientesSchemas['CustomerTags']>('/customer-tags').then((res) => setTags(res.data.tags ?? [])).catch(() => setTags([]));
    api.get('/customers/heard-from').then((res) => setHeardFrom(res.data?.ready ? res.data.options ?? [] : [])).catch(() => setHeardFrom([]));
    api.get<SedesSchemas['BranchList']>('/branches').then((res) => setBranches(res.data.branches.map((b) => ({ id: b.id, name: b.name })))).catch(() => setBranches([]));
    loadSegments();
  }, []);

  const loadSegments = () => {
    api.get<ClientesSchemas['CustomerSegments']>('/customers/segments').then((res) => setSegments(res.data)).catch(() => setSegments(null));
  };

  const changeView = (next: 'table' | 'board') => {
    setView(next);
    try {
      window.localStorage.setItem(VIEW_KEY, next);
    } catch {}
  };

  const moveCustomer = (customerId: string, stageId: string) => {
    const target = board?.stages.find((stage) => stage.id === stageId);
    const row = [...boardRows, ...customers].find((c) => c.id === customerId);
    if (target?.system_key === 'booked' && row && !row.next_visit && hasModule('agenda') && can('agenda.create')) {
      openNew({ customer: { id: row.id, code: row.code ?? '', first_name: row.first_name, last_name: row.last_name, phone: row.phone, document_number: row.document_number } });
      return;
    }
    const from = Object.entries(stageColumns).find(([, column]) => column.rows.some((c) => c.id === customerId))?.[0];
    if (row && from) {
      setStageColumns((current) => ({
        ...current,
        [from]: { ...current[from], rows: current[from].rows.filter((c) => c.id !== customerId), total: Math.max(0, current[from].total - 1) },
        [stageId]: { ...(current[stageId] ?? { rows: [], total: 0, spend: null, page: 1 }), rows: [{ ...row, pipeline_stage_id: stageId }, ...(current[stageId]?.rows ?? [])], total: (current[stageId]?.total ?? 0) + 1 },
      }));
    }
    list.setRows((current) => current.map((c) => (c.id === customerId ? { ...c, pipeline_stage_id: stageId } : c)));
    api.put(`/customers/${customerId}/stage`, { stage_id: stageId, source: 'board' })
      .then((res) => setBoard((current) => (current ? { ...current, stages: res.data.stages } : current)))
      .catch((error) => {
        loadColumns();
        list.reload();
        setModalConfig({ isOpen: true, type: 'alert', title: 'No se pudo mover la tarjeta', message: apiError(error, 'Inténtalo de nuevo.') });
      });
  };

  const filterConfigs: FilterConfig[] = [
    ...(segments?.segments.length ? [{
      id: 'segment',
      label: 'Grupo',
      type: 'select' as const,
      fromTab: true,
      options: segments.segments.map((seg) => ({ label: segmentLabel(seg.key, vocab.pick), value: seg.key })),
    }] : []),
    {
      id: 'biological_sex',
      label: 'Sexo Biológico',
      type: 'select',
      options: [
        { label: 'Masculino', value: 'M' },
        { label: 'Femenino', value: 'F' },
        { label: 'Otro', value: 'O' },
      ]
    },
    ...(branches.length > 1 ? [{
      id: 'home_branch_id',
      label: 'Sede habitual',
      type: 'select' as const,
      options: branches.map((b) => ({ label: b.name, value: b.id })),
    }] : []),
    ...(heardFrom.length > 0 ? [{
      id: 'heard_from',
      label: 'Cómo nos conoció',
      type: 'select' as const,
      options: heardFrom.map((o) => ({ label: o, value: o })),
    }] : []),
    ...(tags.length > 0 ? [{
      id: 'tag_id',
      label: 'Etiqueta',
      type: 'select' as const,
      options: tags.map((t) => ({ label: t.name, value: t.id })),
    }] : []),
  ];

  const listParams = { search: searchTerm, ...filters, segment: activeTab === 'all' ? undefined : activeTab };
  const list = useServerList<Customer, ClientesSchemas['CustomerPage']>({
    url: '/customers',
    params: listParams,
    errorMessage: (error) => apiError(error, 'No se pudo cargar la lista de clientes.'),
  });
  const customers = list.rows;
  const sexCounts = list.response?.sex_counts ?? null;

  const [stageColumns, setStageColumns] = useState<Record<string, { rows: Customer[]; total: number; spend: number | null; page: number }>>({});
  const [loadingStage, setLoadingStage] = useState<string | null>(null);
  const boardRows = Object.values(stageColumns).flatMap((column) => column.rows);
  const columnsKey = JSON.stringify([listParams, (board?.stages ?? []).map((stage) => stage.id), view]);

  const fetchColumn = useCallback(async (stageId: string, page: number) => {
    const res = await api.get<ClientesSchemas['CustomerPage']>('/customers', { params: { ...JSON.parse(columnsKey)[0], stage_id: stageId, page, per_page: PAGE_SIZE * 2 } });
    return { rows: res.data.data ?? [], total: Number(res.data.total ?? 0), spend: res.data.stage_spend ?? null };
  }, [columnsKey]);

  const loadColumns = useCallback(() => {
    if (view !== 'board' || !board?.ready) return;
    const stages = board.stages.map((stage) => stage.id);
    Promise.all(stages.map((id) => fetchColumn(id, 1).then((column) => [id, { ...column, page: 1 }] as const)))
      .then((loaded) => setStageColumns(Object.fromEntries(loaded)))
      .catch(() => setBoardError('No se pudo cargar el tablero.'));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [fetchColumn]);

  useEffect(() => {
    const timer = window.setTimeout(loadColumns, 60);
    return () => window.clearTimeout(timer);
  }, [loadColumns]);

  const moreInColumn = (stageId: string) => {
    const column = stageColumns[stageId];
    if (!column) return;
    setLoadingStage(stageId);
    fetchColumn(stageId, column.page + 1)
      .then((next) => setStageColumns((current) => {
        const seen = new Set(current[stageId]?.rows.map((c) => c.id));
        return { ...current, [stageId]: { rows: [...(current[stageId]?.rows ?? []), ...next.rows.filter((c) => !seen.has(c.id))], total: next.total, spend: next.spend, page: column.page + 1 } };
      }))
      .catch(() => setBoardError('No se pudo cargar el tablero.'))
      .finally(() => setLoadingStage(null));
  };

  const fetchCustomers = () => {
    list.reload();
    loadColumns();
  };

  const handleSearchChange = (val: string) => {
    setSearchTerm(val);
  };

  const handleFilterChange = (filterId: string, value: any) => {
    if (filterId === 'segment') { setActiveTab(value ? String(value) : 'all'); return; }
    setFilters((current) => ({ ...current, [filterId]: value }));
  };

  const handleMetricCardClick = (sexValue: string) => {
    setFilters((current) => ({ ...current, biological_sex: current.biological_sex === sexValue ? '' : sexValue }));
  };

  const handleDelete = (id: string) => {
    setModalConfig({
      isOpen: true,
      type: 'confirm',
      variant: 'danger',
      title: `¿Eliminar ${clientLower}?`,
      message: `¿Estás seguro de eliminar este ${clientLower}? Esta acción se puede revertir desde la papelera.`,
      confirmText: 'Sí, eliminar',
      cancelText: 'Cancelar',
      onConfirm: async () => {
        try {
          setIsActionLoading(true);
          await api.delete(`/customers/${id}`);
          fetchCustomers();
          setModalConfig(prev => ({ ...prev, isOpen: false }));
        } catch (error) {
          setModalConfig({ isOpen: true, type: 'alert', variant: 'danger', title: 'No se pudo eliminar', message: apiError(error, 'Inténtalo de nuevo.'), confirmText: 'Entendido' });
        } finally {
          setIsActionLoading(false);
        }
      }
    });
  };

  const safeCustomers = Array.isArray(customers) ? customers : [];
  const totalMale = sexCounts ? sexCounts.M : safeCustomers.filter(p => p.biological_sex === 'M' || p.biological_sex?.toLowerCase() === 'masculino').length;
  const totalFemale = sexCounts ? sexCounts.F : safeCustomers.filter(p => p.biological_sex === 'F' || p.biological_sex?.toLowerCase() === 'femenino').length;

  const metricCards: MetricCardItem[] = [
    {
      title: 'Hombres',
      value: totalMale,
      icon: <Mars size={18} />,
      iconColorClass: 'text-blue-500',
      borderColorClass: filters.biological_sex === 'M' ? 'border-blue-500 ring-2 ring-blue-500/20' : 'hover:border-blue-300',
      onClick: () => handleMetricCardClick('M'),
    },
    {
      title: 'Mujeres',
      value: totalFemale,
      icon: <Venus size={18} />,
      iconColorClass: 'text-pink-500',
      borderColorClass: filters.biological_sex === 'F' ? 'border-pink-500 ring-2 ring-pink-500/20' : 'hover:border-pink-300',
      onClick: () => handleMetricCardClick('F'),
    }
  ];

  const exportColumns: ExportColumn<Customer>[] = [
    { header: 'Código', value: (c) => c.code },
    { header: vocab.client, value: (c) => `${c.first_name} ${c.last_name}`.trim() },
    { header: 'Correo', value: (c) => c.email },
    ...(usesDependents ? [{ header: vocab.dependents, value: (c: Customer) => (c.dependents ?? []).map((d) => d.name).join(', ') }] : []),
    { header: 'Documento', value: (c) => c.document_number },
    { header: 'Teléfono', value: (c) => formatPhone(c.phone) },
    { header: 'Etiquetas', value: (c) => (c.tags ?? []).map((t) => t.name).join(', ') },
    { header: 'Distrito', value: (c) => c.district },
    { header: 'Sexo biológico', value: (c) => (c.biological_sex === 'M' ? 'Masculino' : c.biological_sex === 'F' ? 'Femenino' : c.biological_sex ? 'Otro' : '') },
    ...(board?.ready ? [{ header: 'Etapa', value: (c: Customer) => stageOf(board, c.pipeline_stage_id)?.name }] : []),
    { header: 'Segmento', value: (c) => (c.insights?.segments ?? []).map((k) => segmentLabel(k, vocab.pick)).join(', ') },
    { header: 'Visitas', type: 'number', value: (c) => c.insights?.visits ?? 0 },
    { header: 'Última visita', type: 'date', value: (c) => c.last_visit },
    { header: 'Próxima cita', type: 'date', value: (c) => c.next_visit },
    ...(safeCustomers.some((c) => c.insights?.spend_12m != null) ? [{ header: 'Gasto de 12 meses', type: 'money' as const, value: (c: Customer) => c.insights?.spend_12m ?? 0 }] : []),
    ...(safeCustomers.some((c) => c.insights?.points != null) ? [{ header: 'Puntos', type: 'number' as const, value: (c: Customer) => c.insights?.points ?? 0 }] : []),
    { header: 'Origen', value: (c) => c.insights?.origin_label ?? '' },
    ...(heardFrom.length > 0 ? [{ header: 'Cómo nos conoció', value: (c: Customer) => c.heard_from ?? '' }] : []),
    { header: 'Registrado', type: 'date', value: (c) => c.created_at },
  ];

  const allColumns: (Column<Customer> | null)[] = [
    {
      header: 'Código',
      cell: (pat) => (
        <div key={`code-${pat.id}`} className="font-mono text-xs font-semibold text-slate-700">
          {pat.code ? pat.code : <span className="text-slate-500 font-normal italic">Sin código</span>}
        </div>
      ),
    },
    {
      header: vocab.client,
      cell: (pat) => (
        <div key={`name-${pat.id}`} className={styles.customerCell}>
          <div className={styles.avatar}>
            <User size={16} />
          </div>
          <div>
            <div className="flex items-center gap-2">
              <Link href={`/customers/${pat.id}`} data-customer-link={pat.id} className={`${styles.customerName} hover:text-brand-accent transition-colors`}>
                {`${pat.first_name} ${pat.last_name}`}
              </Link>
            </div>
            <span className="block text-xs text-slate-500 font-mono">
              {pat.email ? pat.email : 'Sin correo electrónico'}
            </span>
            {(pat.tags?.length ?? 0) > 0 && (
              <span className="flex flex-wrap gap-1 mt-1">
                {pat.tags!.map((t) => <TagChip key={t.id} tag={t} size="sm" />)}
              </span>
            )}
            {pat.online_booking && (
              <span
                data-online-booking={pat.online_booking.blocked ? 'blocked' : 'note'}
                title={[missesLabel(pat.online_booking), blockLabel(pat.online_booking)].filter(Boolean).join('. ')}
                className={`inline-block mt-1 px-2 py-0.5 text-[11px] font-semibold rounded-md ${pat.online_booking.blocked ? 'bg-rose-50 text-rose-700' : 'bg-amber-50 text-amber-700'}`}
              >
                {pat.online_booking.blocked ? 'Sin reserva en línea' : `${pat.online_booking.misses} ${pat.online_booking.misses === 1 ? 'inasistencia' : 'inasistencias'} en línea`}
              </span>
            )}
          </div>
        </div>
      ),
    },
    usesDependents ? {
      header: vocab.dependents,
      cell: (pat) => (
        <div key={`dependents-${pat.id}`} className="flex flex-wrap gap-1">
          {pat.dependents && pat.dependents.length > 0 ? (
            pat.dependents.map((dep) => (
              <span key={dep.id} title={dep.species ?? undefined} className="px-2 py-0.5 text-xs font-medium bg-amber-50 text-amber-700 rounded-md border border-amber-100">
                {dep.name}
              </span>
            ))
          ) : (
            <span className="text-xs text-slate-500 italic">Sin registrar</span>
          )}
        </div>
      ),
    } : null,
    {
      header: 'Documento',
      cell: (pat) => (
        <div key={`doc-${pat.id}`} className="text-sm font-medium text-slate-700 font-mono">
          {pat.document_number ? pat.document_number : <span className="text-slate-500 italic font-normal">No registrado</span>}
        </div>
      ),
    },
    {
      header: 'Contacto / Ubicación',
      cell: (pat) => (
        <div key={`contact-${pat.id}`} className="space-y-0.5 text-xs text-slate-600">
          <div className="flex items-center gap-1.5">
            <Phone size={12} className="text-slate-500" />
            <span>{formatPhone(pat.phone) || 'Sin teléfono'}</span>
          </div>
          <div className="flex items-center gap-1.5 text-slate-500">
            <MapPin size={12} />
            <span>{pat.district || 'Sin distrito'}</span>
          </div>
        </div>
      ),
    },
    board?.ready ? {
      header: 'Etapa',
      cell: (pat) => {
        const stage = stageOf(board, pat.pipeline_stage_id);
        return stage ? (
          <span key={`stage-${pat.id}`} data-stage-cell className="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-700 whitespace-nowrap">
            <span className="w-2 h-2 rounded-full shrink-0" style={{ backgroundColor: stage.color }} />
            {stage.name}
          </span>
        ) : null;
      },
    } : null,
    {
      header: 'Segmento',
      cell: (pat) => (pat.insights?.segments?.length ?? 0) > 0 ? (
        <div key={`seg-${pat.id}`} data-segments-cell className="flex flex-wrap gap-1 max-w-48">
          {pat.insights!.segments.map((k) => (
            <span key={k} className={`px-2 py-0.5 text-[11px] font-semibold rounded-md whitespace-nowrap ${SEGMENT_TONES[k] ?? 'bg-slate-100 text-slate-600'}`}>{segmentLabel(k, vocab.pick)}</span>
          ))}
        </div>
      ) : <span key={`seg-${pat.id}`} className="text-xs text-slate-500">—</span>,
    },
    {
      header: 'Visitas',
      cell: (pat) => {
        const days = daysSince(pat.last_visit);
        return (
          <div key={`visits-${pat.id}`} data-visits-cell className="text-xs text-slate-600 whitespace-nowrap">
            <span className="block text-sm font-bold text-slate-800">{pat.insights?.visits ?? 0}</span>
            <span className="block">{days === null ? 'Sin visitas' : days === 0 ? 'Vino hoy' : `Hace ${days} ${days === 1 ? 'día' : 'días'}`}</span>
          </div>
        );
      },
    },
    {
      header: 'Próxima cita',
      cell: (pat) => (
        <div key={`next-${pat.id}`} className="text-xs text-slate-600 whitespace-nowrap">
          {pat.next_visit ? <><span className="block font-semibold text-slate-800 first-letter:uppercase">{formatDate(dateOf(pat.next_visit), { weekday: 'short', day: 'numeric', month: 'short' })}</span><span className="block">{timeOf(pat.next_visit)}</span></> : <span className="text-slate-500">—</span>}
        </div>
      ),
    },
    safeCustomers.some((c) => c.insights?.spend_12m != null) || safeCustomers.some((c) => c.insights?.points != null) ? {
      header: 'Gasto y puntos',
      cell: (pat) => (
        <div key={`spend-${pat.id}`} className="text-xs text-slate-600 whitespace-nowrap">
          {pat.insights?.spend_12m != null && <span className="block font-semibold text-slate-800" title="Gasto de los últimos 12 meses">{formatMoney(pat.insights.spend_12m, currency)}</span>}
          {pat.insights?.points != null && <span className="block">{pat.insights.points} pts</span>}
        </div>
      ),
    } : null,
    {
      header: 'Origen',
      cell: (pat) => <span key={`origin-${pat.id}`} className="text-xs text-slate-600 whitespace-nowrap">{pat.insights?.origin_label ?? '—'}</span>,
    },
    {
      header: 'Sexo Biológico',
      cell: (pat) => {
        const sex = pat.biological_sex;
        if (!sex) return <span key={`sex-${pat.id}`} className="text-xs text-slate-500">Sin indicar</span>;
        const label = sex === 'M' ? 'Masculino' : sex === 'F' ? 'Femenino' : 'Otro';
        const badgeColor = sex === 'M' ? 'bg-blue-50 text-blue-600' : sex === 'F' ? 'bg-pink-50 text-pink-600' : 'bg-slate-100 text-slate-600';
        return (
          <Badge key={`sex-${pat.id}`} tone={badgeColor}>
            {label}
          </Badge>
        );
      },
    },
    {
      header: 'Acciones',
      cell: (pat) => (
        <div key={`actions-${pat.id}`} className="flex items-center gap-1">
          <Link
            href={`/customers/${pat.id}`}
            title={`Ver la historia de este ${clientLower}`}
            className="p-1.5 text-slate-500 hover:text-indigo-600 hover:bg-indigo-50 rounded-lg transition-colors"
          >
            <Eye size={16} />
          </Link>
          <Can permission="customers.edit" what={`editar ${vocab.clients.toLowerCase()}`}><button 
            onClick={() => { setEditingCustomer(pat); setShowFormModal(true); }}
            title={`Editar ${clientLower}`}
            className="p-1.5 text-slate-500 hover:text-blue-600 hover:bg-blue-50 rounded-lg transition-colors"
          >
            <Pencil size={16} />
          </button></Can>
          <Can permission="customers.delete" what={`eliminar ${vocab.clients.toLowerCase()}`}><button 
            onClick={() => handleDelete(pat.id)}
            title={`Eliminar ${clientLower}`}
            className="p-1.5 text-slate-500 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors"
          >
            <Trash2 size={16} />
          </button></Can>
        </div>
      ),
    },
  ];

  const columns = allColumns.filter((column): column is Column<Customer> => column !== null);

  return (
    <div className="space-y-6 mb-8">
      <div className="mb-6">
        {activeTab !== 'all' && activeTab !== 'debt' && hasModule('marketing') && can('campaigns.create') && can('campaigns.view') && <SegmentBar segment={activeTab} />}

        <DataTable<Customer>
          title={vocab.clients}
          primaryActionLabel={`${vocab.pick('client', 'Nuevo', 'Nueva')} ${vocab.client.toLowerCase()}`}
          onPrimaryAction={() => { setEditingCustomer(null); setShowFormModal(true); }} primaryPermission="customers.create"
          tabs={[
            { id: 'all', label: `${vocab.pick('client', 'Todos los', 'Todas las')} ${vocab.clients.toLowerCase()}`, count: segments?.total ?? Number(list.response?.total ?? safeCustomers.length) },
            ...(segments?.segments ?? []).map((seg) => ({ id: seg.key, label: segmentLabel(seg.key, vocab.pick), count: seg.count })),
          ]}
          activeTab={activeTab}
          onTabChange={(id) => setActiveTab(id)}
          searchTerm={searchTerm}
          onSearchChange={handleSearchChange}
          filterConfigs={filterConfigs}
          filterValues={{ ...filters, segment: activeTab === 'all' ? '' : activeTab }}
          onFilterChange={handleFilterChange}
          columns={columns}
          dateFilters={[
            { id: 'created_at', label: 'Fecha de registro', value: (c) => c.created_at },
          ]}
          sortOptions={[
            { id: 'created_at', label: 'Fecha de registro', type: 'date', value: (c) => c.created_at },
            { id: 'code', label: 'Código', value: (c) => c.code },
            { id: 'first_name', label: 'Nombre', value: (c) => `${c.first_name} ${c.last_name}` },
            { id: 'last_name', label: 'Apellido', value: (c) => `${c.last_name} ${c.first_name}` },
            { id: 'document', label: 'Documento', value: (c) => c.document_number },
            { id: 'district', label: 'Distrito', value: (c) => c.district },
            { id: 'last_visit', label: 'Última visita', type: 'date', value: (c) => c.last_visit },
            { id: 'visits', label: 'Visitas', type: 'number', value: (c) => c.insights?.visits ?? 0 },
            ...(safeCustomers.some((c) => c.insights?.spend_12m != null) ? [{ id: 'spend', label: 'Gasto de 12 meses', type: 'number' as const, value: (c: Customer) => c.insights?.spend_12m ?? 0 }] : []),
          ]}
          data={safeCustomers}
          server={list.server}
          exportTitle={vocab.clients}
          exportScreen="customers"
          exportPermission="customers.export"
          exportColumns={exportColumns}

          getItemKey={(p) => p.id}
          entityLabel={`${vocab.clients.toLowerCase()} ${vocab.pick('client', 'registrados', 'registradas')}`}
          metricCards={metricCards}
          headerActions={(
            <div className="flex flex-wrap items-center gap-2">
              <Can permission="customers.edit" what={`editar ${vocab.clients.toLowerCase()}`}>
                <button type="button" data-action="manage-tags" onClick={() => setManagingTags(true)} className="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border border-slate-200 bg-white text-sm font-semibold text-brand-ink hover:bg-slate-50">
                  <Tag size={16} /> Etiquetas
                </button>
              </Can>
              <Can permission="customers.import" what={`importar ${vocab.clients.toLowerCase()}`}>
                <button type="button" data-action="import-customers" onClick={() => setImporting(true)} className="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border border-slate-200 bg-white text-sm font-semibold text-brand-ink hover:bg-slate-50">
                  <FileSpreadsheet size={16} /> Importar
                </button>
              </Can>
            </div>
          )}
          view={view}
          onViewChange={changeView}
          boardView={() => (
            board?.ready ? (
              <CustomerBoard
                rows={boardRows}
                totals={Object.fromEntries(Object.entries(stageColumns).map(([id, column]) => [id, { count: column.total, spend: column.spend }]))}
                onMore={moreInColumn}
                loadingStage={loadingStage}
                info={board}
                clientWord={vocab.client}
                onMove={moveCustomer}
                currency={currency}
                segmentName={(key) => segmentLabel(key, vocab.pick)}
                onEditColumns={board.can_edit_columns ? () => setEditingColumns(true) : undefined}
                onSchedule={hasModule('agenda') && can('agenda.create') ? (row) => openNew({ customer: { id: row.id, code: row.code ?? '', first_name: row.first_name, last_name: row.last_name, phone: row.phone, document_number: row.document_number } }) : undefined}
                onWrite={can('messages.create') ? (row) => setWritingTo({ id: row.id, code: row.code ?? '', first_name: row.first_name, last_name: row.last_name, phone: row.phone, document_number: row.document_number }) : undefined}
              />
            ) : (
              <p role="alert" data-board-not-ready className="m-4 text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                {board?.message ?? (boardError || 'Cargando el tablero...')}
              </p>
            )
          )}
        />
      </div>

      {board?.ready && (
        <BoardColumnsEditor
          isOpen={editingColumns}
          info={board}
          clientsWord={vocab.clients}
          onClose={() => setEditingColumns(false)}
          onSaved={(info) => { setBoard(info); fetchCustomers(); }}
        />
      )}

      <FormCustomer
        isOpen={showFormModal}
        onClose={() => {
          setShowFormModal(false);
          setEditingCustomer(null);
          if (usesDependents) fetchCustomers();
        }}
        initialData={editingCustomer}
        onSubmitSuccess={() => { fetchCustomers(); loadBoard(); loadSegments(); }}
      />

      <CustomerImport
        isOpen={importing}
        clientsWord={vocab.clients}
        onClose={() => setImporting(false)}
        onImported={() => { fetchCustomers(); loadBoard(); loadSegments(); }}
      />

      <TagsManager
        isOpen={managingTags}
        clientsWord={vocab.clients}
        onClose={() => setManagingTags(false)}
        onChanged={(list) => { setTags(list); fetchCustomers(); }}
      />

      <ComposePanel
        isOpen={writingTo !== null}
        customer={writingTo}
        onClose={() => setWritingTo(null)}
        onSaved={(_message, notice) => { setWritingTo(null); setModalConfig({ isOpen: true, type: 'alert', title: 'Mensaje', message: notice }); }}
      />

      {panels}

      <AppModal
        isOpen={modalConfig.isOpen}
        type={modalConfig.type || 'alert'}
        variant={modalConfig.variant || 'default'}
        title={modalConfig.title}
        message={modalConfig.message}
        confirmText={modalConfig.confirmText || 'Aceptar'}
        cancelText={modalConfig.cancelText || 'Cancelar'}
        isLoading={isActionLoading}
        maxWidth="max-w-xl"
        onConfirm={modalConfig.onConfirm || (() => setModalConfig({ ...modalConfig, isOpen: false }))}
        onClose={() => setModalConfig({ ...modalConfig, isOpen: false })}
      />
    </div>
  );
}