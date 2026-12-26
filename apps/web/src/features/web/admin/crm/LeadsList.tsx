'use client';

import Link from 'next/link';
import Badge from '@/app/components/common/Badge';
import { DataTable, type Column, type SortOption } from '@/app/components/ui/table/DataTable';
import { useServerList } from '@/app/components/ui/table/useServerList';
import { apiError } from '@/features/appointments/appointments';
import { STAGE_TONE, isLate, money, shortWhen, when, type Lead } from '../leads';
import { InterestBadge } from './ui';

const columns: Column<Lead>[] = [
  { header: 'Interesado', sortId: 'name', cell: (l) => <Link href={`/admin/funnel/${l.id}`} data-lead-link={l.name} className="block"><span className="block font-bold text-brand-accent hover:text-brand-ink">{l.name}</span><span className="block text-xs text-slate-500">{[l.business, l.phone, l.email].filter(Boolean).join(' · ')}</span></Link> },
  { header: 'Rubro y canal', cell: (l) => <span className="text-sm">{l.business_type_name ?? 'Sin rubro'}<span className="block text-xs text-slate-500">{l.channel_label}</span></span> },
  { header: 'Etapa', cell: (l) => <Badge tone={STAGE_TONE[l.stage]} bold nowrap>{l.stage_label}</Badge> },
  { header: 'Interés', sortId: 'score', cell: (l) => (l.interest ? <InterestBadge lead={l} /> : '—') },
  { header: 'Responsable', cell: (l) => l.owner_name ?? 'Sin responsable' },
  { header: 'Valor al mes', sortId: 'value', cell: (l) => (l.monthly_value ? money(l.currency_symbol, l.monthly_value) : '—') },
  { header: 'Próxima tarea', sortId: 'task', cell: (l) => (l.next_task ? <span className={`text-sm ${isLate(l.next_task.due_at) ? 'font-semibold text-rose-700' : ''}`}>{l.next_task.title}<span className="block text-xs">{shortWhen(l.next_task.due_at)}{isLate(l.next_task.due_at) ? ' (vencida)' : ''}</span></span> : '—') },
  { header: 'Llegó', sortId: 'created', cell: (l) => <span className="text-sm">{when(l.created_at)}</span> },
];

const sorts: SortOption<Lead>[] = [
  { id: 'created', label: 'Fecha de llegada', type: 'date', value: (l) => l.created_at },
  { id: 'task', label: 'Próxima tarea', type: 'date', value: (l) => l.next_task?.due_at },
  { id: 'score', label: 'Interés', type: 'number', value: (l) => l.score },
  { id: 'value', label: 'Valor al mes', type: 'number', value: (l) => Number(l.monthly_value ?? 0) },
  { id: 'name', label: 'Nombre', value: (l) => l.name },
];

const keyOf = (lead: Lead) => lead.id;

export default function LeadsList({ params }: { params: Record<string, unknown> }) {
  const { rows, server } = useServerList<Lead>({ url: '/admin/web/leads', params: { ...params, view: 'list' }, rowKey: keyOf, errorMessage: (err) => apiError(err, 'No se pudieron cargar los interesados.') });
  return <DataTable<Lead> title="Interesados" columns={columns} data={rows} server={server} sortOptions={sorts} getItemKey={keyOf} entityLabel={server.total === 1 ? 'interesado' : 'interesados'} />;
}
