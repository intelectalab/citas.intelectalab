'use client';

import Badge from '@/app/components/common/Badge';
import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { ClipboardList, Eye, EyeOff, FileCheck2, FilePen } from 'lucide-react';
import { DataTable, type Column, type ExportColumn, type FilterConfig, type MetricCardItem } from '@/app/components/ui/table/DataTable';
import styles from '@/app/components/ui/table/DataTable.module.css';
import { useServerList } from '@/app/components/ui/table/useServerList';
import type { FichasSchemas } from '@/types/panel';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import { addDays, apiError, dateOf, formatDate, timeOf, todayISO } from '@/features/appointments/appointments';
import RecordPanel from './RecordPanel';
import { RECORD_STATUS, type CareRecord } from '../records';
import { CustomerLink, ProfessionalLink } from '@/app/components/common/PersonLink';

const PERIODS: { id: string; label: string; days: number | null }[] = [
  { id: '30', label: 'Últimos 30 días', days: 30 },
  { id: '90', label: 'Últimos 90 días', days: 90 },
  { id: 'all', label: 'Todas', days: null },
];

const CARDS: { id: string; title: string; icon: React.ReactNode; color: string; active: string; hover: string }[] = [
  { id: 'draft', title: 'Borradores', icon: <FilePen size={18} />, color: 'text-amber-600', active: 'border-amber-500 ring-2 ring-amber-500/20', hover: 'hover:border-amber-300' },
  { id: 'locked', title: 'Firmadas', icon: <FileCheck2 size={18} />, color: 'text-emerald-600', active: 'border-emerald-500 ring-2 ring-emerald-500/20', hover: 'hover:border-emerald-300' },
];

export default function RecordsTable() {
  const router = useRouter();
  const { user, can } = useAuth();
  const canTemplates = can('record_templates.create') || can('record_templates.edit') || can('record_templates.delete');
  const vocab = useVocabulary();
  const [period, setPeriod] = useState('30');
  const [dateRange, setDateRange] = useState<{ from: string; to: string } | null>(null);
  const [searchTerm, setSearchTerm] = useState('');
  const [status, setStatus] = useState('');
  const [openAppointmentId, setOpenAppointmentId] = useState<string | null>(null);

  const usesDependents = Boolean(user?.tenant?.dependents?.enabled);

  const days = PERIODS.find((p) => p.id === period)!.days;
  const list = useServerList<CareRecord, FichasSchemas['CareRecordsPage']>({
    url: '/care-records',
    params: { from: !dateRange && days ? addDays(todayISO(), -(days - 1)) : '', search: searchTerm.trim(), status },
    errorMessage: (err) => apiError(err, 'No se pudieron cargar las fichas.'),
  });
  const counts = list.response?.counts;

  const metricCards: MetricCardItem[] = [
    {
      title: 'Fichas del periodo',
      value: counts?.all ?? 0,
      icon: <ClipboardList size={18} />,
      iconColorClass: 'text-slate-500',
      borderColorClass: !status ? 'border-slate-400 ring-2 ring-slate-400/20' : 'hover:border-slate-300',
      onClick: () => setStatus(''),
    },
    ...CARDS.map((card) => ({
      title: card.title,
      value: card.id === 'draft' ? counts?.draft ?? 0 : counts?.locked ?? 0,
      icon: card.icon,
      iconColorClass: card.color,
      borderColorClass: status === card.id ? card.active : card.hover,
      onClick: () => setStatus(status === card.id ? '' : card.id),
    })),
  ];

  const filterConfigs: FilterConfig[] = [
    { id: 'status', label: 'Estado', type: 'select', options: Object.entries(RECORD_STATUS).map(([value, item]) => ({ value, label: item.label })) },
  ];

  const exportColumns: ExportColumn<CareRecord>[] = [
    { header: 'Fecha', type: 'datetime', value: (r) => r.appointment?.starts_at ?? r.created_at },
    { header: 'Cita', value: (r) => r.appointment?.code ?? '' },
    { header: vocab.client, value: (r) => r.customer?.name ?? '' },
    { header: 'Código', value: (r) => r.customer?.code ?? '' },
    ...(usesDependents ? [{ header: vocab.dependent, value: (r: CareRecord) => r.dependent?.name ?? '' }] : []),
    { header: 'Ficha', value: (r) => r.template_name ?? '' },
    { header: 'Servicio', value: (r) => r.appointment?.service ?? '' },
    { header: 'Privada', value: (r) => (r.is_private ? 'Sí' : 'No') },
    { header: vocab.pro, value: (r) => r.professional ?? r.author ?? '' },
    { header: 'Estado', value: (r) => RECORD_STATUS[r.status]?.label ?? r.status },
    { header: 'Firmada el', type: 'datetime', value: (r) => r.signed_at },
  ];

  const columns: Column<CareRecord>[] = [
    {
      header: 'Fecha',
      cell: (r) => {
        const date = r.appointment?.starts_at ?? r.created_at;
        return (
          <div key={`date-${r.id}`}>
            <span className="block text-sm font-semibold text-slate-800 first-letter:uppercase">
              {formatDate(dateOf(date), { weekday: 'short', day: '2-digit', month: 'short', year: 'numeric' })}
            </span>
            <span className="block text-xs text-slate-500">{timeOf(date)}{r.appointment ? ` · ${r.appointment.code}` : ''}</span>
          </div>
        );
      },
    },
    {
      header: vocab.client,
      cell: (r) => (
        <div key={`customer-${r.id}`}>
          <CustomerLink id={r.customer?.id} className={styles.customerName}>{r.customer?.name ?? '—'}</CustomerLink>
          <button type="button" data-open={r.id} onClick={() => setOpenAppointmentId(r.appointment_id)} className="block text-left text-xs text-slate-500 hover:text-brand-accent transition-colors">
            {usesDependents && r.dependent ? `${vocab.dependent}: ${r.dependent.name}` : r.customer?.code} · ver ficha
          </button>
        </div>
      ),
    },
    {
      header: 'Ficha',
      cell: (r) => (
        <div key={`template-${r.id}`}>
          <span className="flex items-center gap-1.5 text-sm text-slate-700">
            {r.template_name ?? '—'}
            {r.is_private && <span title="Privada: solo la ve quien la escribió"><EyeOff size={13} className="text-violet-600" /></span>}
          </span>
          <span className="block text-xs text-slate-500">{r.appointment?.service ?? ''}</span>
        </div>
      ),
    },
    {
      header: vocab.pro,
      cell: (r) => <ProfessionalLink key={`pro-${r.id}`} id={r.professional ? r.professional_id : null} className="text-sm text-slate-700">{r.professional ?? r.author ?? '—'}</ProfessionalLink>,
    },
    {
      header: 'Estado',
      cell: (r) => (
        <Badge key={`status-${r.id}`} tone={RECORD_STATUS[r.status]?.badge ?? ''}>
          {RECORD_STATUS[r.status]?.label ?? r.status}
        </Badge>
      ),
    },
    {
      header: 'Acciones',
      cell: (r) => (
        <button
          key={`actions-${r.id}`}
          onClick={() => setOpenAppointmentId(r.appointment_id)}
          disabled={!r.appointment_id}
          title="Ver la ficha"
          className="p-1.5 text-slate-500 hover:text-indigo-600 hover:bg-indigo-50 rounded-lg transition-colors disabled:opacity-30"
        >
          <Eye size={16} />
        </button>
      ),
    },
  ];

  return (
    <div className="space-y-6 mb-8">
      <div className="mb-6">
        <DataTable<CareRecord>
          title="Fichas de atención"
          primaryActionLabel="Plantillas de ficha"
          onPrimaryAction={canTemplates ? () => router.push('/records/templates') : undefined}
          tabs={PERIODS.map((p) => ({ id: p.id, label: p.label, count: p.id === period && !dateRange ? counts?.all : undefined }))}
          activeTab={dateRange ? '' : period}
          onTabChange={(id) => { setPeriod(id); setStatus(''); }}
          searchTerm={searchTerm}
          onSearchChange={setSearchTerm}
          filterConfigs={filterConfigs}
          filterValues={{ status }}
          onFilterChange={(_, value) => setStatus(value)}
          columns={columns}
          exportTitle="Fichas de atención"
          exportScreen="records"
          exportColumns={exportColumns}
          dateFilters={[
            { id: 'created_at', label: 'Fecha de la ficha', value: (r) => r.created_at, onRange: setDateRange, clearOnTab: true },
          ]}
          sortOptions={[
            { id: 'created_at', label: 'Fecha', type: 'date', value: (r) => r.created_at },
            { id: 'customer', label: vocab.client, value: (r) => r.customer?.name },
            { id: 'template', label: 'Ficha', value: (r) => r.template_name },
            { id: 'professional', label: vocab.pro, value: (r) => r.professional },
            { id: 'status', label: 'Estado', value: (r) => r.status },
          ]}
          data={list.rows}
          server={list.server}
          getItemKey={(r) => r.id}
          entityLabel="fichas"
          metricCards={metricCards}
        />
      </div>

      <RecordPanel appointmentId={openAppointmentId} onClose={() => setOpenAppointmentId(null)} onChanged={list.reload} />
    </div>
  );
}
