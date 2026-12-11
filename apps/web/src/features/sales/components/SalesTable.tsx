'use client';

import Badge from '@/app/components/common/Badge';
import { ErrorAlert } from '@/app/components/common/Alert';
import { useEffect, useState } from 'react';
import { useServerList } from '@/app/components/ui/table/useServerList';
import { useRouter } from 'next/navigation';
import { useAuth } from '@/hooks/useAuth';
import { Eye, HandCoins, Receipt, RotateCcw } from 'lucide-react';
import { DataTable, type Column, type ExportColumn, type FilterConfig, type MetricCardItem } from '@/app/components/ui/table/DataTable';
import styles from '@/app/components/ui/table/DataTable.module.css';
import { CustomerLink } from '@/app/components/common/PersonLink';
import type { VentasSchemas } from '@/types/panel';
import { apiError } from '@/features/appointments/appointments';
import { money, momentOf, SALE_BADGES, type SaleRow, type UnbilledAppointment } from '../sales';
import SaleDetailPanel from './SaleDetailPanel';
import ChargePanel from './ChargePanel';
import { useVocabulary } from '@/hooks/useVocabulary';

const VIEWS: { id: 'all' | 'open' | 'paid' | 'refunded' | 'void'; label: string }[] = [
  { id: 'all', label: 'Todas' },
  { id: 'open', label: 'Por cobrar' },
  { id: 'paid', label: 'Pagadas' },
  { id: 'refunded', label: 'Con devolución' },
  { id: 'void', label: 'Anuladas' },
];

const unbilledRow = (a: UnbilledAppointment): SaleRow => ({
  id: `unbilled-${a.appointment_id}`, code: 'Sin venta', status: 'pending' as const, status_label: 'Atendida sin cobrar', created_at: a.at,
  branch_id: a.branch_id, branch_name: a.branch_name, customer: a.customer, appointment_code: a.appointment_code, detail: a.detail ?? '',
  total: a.total, paid: 0, balance: a.total, refunded: 0, invoice_number: null, invoice_label: null, unbilled: true, appointment_id: a.appointment_id,
});

export const ITEM_TYPES: Record<string, string> = { service: 'Servicios', product: 'Productos', package: 'Paquetes', deposit: 'Adelantos', penalty: 'Penalidades', gift_card: 'Gift cards' };

export interface SalesFilter {
  item_type?: string;
  branch_id?: string;
  from?: string;
  to?: string;
}


export default function SalesTable({ initial }: { initial?: SalesFilter } = {}) {
  const vocab = useVocabulary();
  const router = useRouter();
  const { can, hasModule } = useAuth();
  const [view, setView] = useState('all');
  const [searchTerm, setSearchTerm] = useState('');
  const [filters, setFilters] = useState<Record<string, string>>({ branch_id: initial?.branch_id ?? '', status: '', item_type: initial?.item_type ?? '' });
  const initialRange = initial?.from && initial?.to ? { created_at: { kind: 'range' as const, from: initial.from, to: initial.to } } : undefined;
  const [viewing, setViewing] = useState<string | null>(null);
  const [charging, setCharging] = useState<SaleRow | null>(null);
  const [error, setError] = useState('');

  const showUnbilled = view === 'unbilled';
  const list = useServerList<SaleRow, VentasSchemas['SalesPage']>({
    url: '/sales',
    params: { view, search: searchTerm.trim(), ...filters },
    map: (row) => ('appointment_id' in row && !('code' in row) ? unbilledRow(row as UnbilledAppointment) : row as SaleRow),
    onError: (err) => setError(apiError(err, 'No se pudieron cargar las ventas.')),
    onSuccess: () => setError(''),
  });
  const page = list.response;
  const load = list.reload;
  const rows = list.rows;
  const refunded30 = page?.refunded_30d ?? null;


  useEffect(() => {
    const wanted = new URLSearchParams(window.location.search).get('venta');
    if (!wanted) return;
    setViewing(wanted);
    window.history.replaceState(null, '', '/sales');
  }, []);

  const todays = page?.today ?? { count: 0, total: 0 };
  const open = page?.open ?? { count: 0, total: 0 };
  const branchOptions = page?.branches ?? [];
  const usedTypes = new Set(page?.item_types ?? []);
  const typeOptions = Object.entries(ITEM_TYPES).filter(([value]) => usedTypes.has(value) || value === filters.item_type).map(([value, label]) => ({ value, label }));

  const filterConfigs: FilterConfig[] = [
    ...(typeOptions.length > 1 || filters.item_type ? [{ id: 'item_type', label: 'Tipo', type: 'select' as const, options: typeOptions }] : []),
    ...(branchOptions.length > 1 ? [{ id: 'branch_id', label: 'Sede', type: 'select' as const, options: branchOptions }] : []),
    {
      id: 'status', label: 'Estado', type: 'select',
      options: [
        { label: 'Por cobrar', value: 'pending' }, { label: 'Pago parcial', value: 'partial' }, { label: 'Pagada', value: 'paid' },
        { label: 'Devuelta en parte', value: 'partially_refunded' }, { label: 'Devuelta', value: 'refunded' }, { label: 'Anulada', value: 'void' },
      ],
    },
  ];

  const card = (id: string, on: string) => (view === id ? on : 'hover:border-slate-300');

  const metricCards: MetricCardItem[] = [
    {
      title: `Vendido hoy · ${todays.count} ${todays.count === 1 ? 'venta' : 'ventas'}`,
      value: money(todays.total),
      icon: <Receipt size={18} />,
      iconColorClass: 'text-brand-accent',
      borderColorClass: card('all', 'border-brand-accent ring-2 ring-brand-accent/20'),
      onClick: () => setView('all'),
    },
    {
      title: `Por cobrar · ${open.count} ${open.count === 1 ? 'venta' : 'ventas'}`,
      value: money(open.total),
      icon: <HandCoins size={18} />,
      iconColorClass: 'text-amber-600',
      borderColorClass: card('open', 'border-amber-500 ring-2 ring-amber-500/20'),
      onClick: () => setView(view === 'open' ? 'all' : 'open'),
    },
    {
      title: `Devoluciones (30 días) · ${refunded30?.count ?? 0}`,
      value: money(refunded30?.total ?? 0),
      icon: <RotateCcw size={18} />,
      iconColorClass: 'text-rose-600',
      borderColorClass: card('refunded', 'border-rose-500 ring-2 ring-rose-500/20'),
      onClick: () => setView(view === 'refunded' ? 'all' : 'refunded'),
    },
  ];

  const exportColumns: ExportColumn<SaleRow>[] = [
    { header: 'Venta', value: (s) => (s.unbilled ? `Sin venta (cita ${s.appointment_code ?? ''})` : s.code) },
    { header: 'Fecha', type: 'datetime', value: (s) => s.created_at },
    { header: vocab.client, value: (s) => s.customer?.name ?? `Sin ${vocab.client.toLowerCase()}` },
    { header: 'Sede', value: (s) => s.branch_name },
    { header: 'Detalle', value: (s) => s.detail },
    { header: 'Cita', value: (s) => s.appointment_code },
    { header: 'Total', type: 'money', total: true, value: (s) => s.total },
    { header: 'Pagado', type: 'money', total: true, value: (s) => s.paid },
    { header: 'Falta', type: 'money', total: true, value: (s) => (s.status === 'void' ? 0 : s.balance) },
    { header: 'Devuelto', type: 'money', total: true, value: (s) => s.refunded },
    { header: 'Comprobante', value: (s) => s.invoice_number },
    { header: 'Tipo de comprobante', value: (s) => s.invoice_label },
    { header: 'Estado', value: (s) => s.status_label },
  ];

  const columns: Column<SaleRow>[] = [
    {
      header: 'Venta',
      cell: (sale) => (
        <div key={`code-${sale.id}`}>
          <button type="button" data-view={sale.unbilled ? sale.appointment_code ?? '' : sale.code} onClick={() => (sale.unbilled ? setCharging(sale) : setViewing(sale.id))} className={`${styles.customerName} hover:text-brand-accent transition-colors text-left tabular-nums`}>
            {sale.unbilled ? `Cobrar ${sale.appointment_code ?? 'cita'}` : sale.code}
          </button>
          <span className="block text-xs text-slate-500">{momentOf(sale.created_at)}</span>
        </div>
      ),
    },
    {
      header: vocab.client,
      cell: (sale) => (
        <div key={`customer-${sale.id}`}>
          {sale.customer
            ? <CustomerLink id={sale.customer.id} className="text-sm font-semibold text-slate-800">{sale.customer.name}</CustomerLink>
            : <span className="text-sm text-slate-500">Sin cliente</span>}
          <span className="block text-xs text-slate-500">{sale.branch_name ?? '—'}</span>
        </div>
      ),
    },
    {
      header: 'Detalle',
      cell: (sale) => (
        <div key={`detail-${sale.id}`} className="max-w-[14rem]">
          <span className="block text-sm text-slate-700 truncate" title={sale.detail}>{sale.detail || '—'}</span>
          {sale.appointment_code && <span className="block text-xs text-slate-500">Cita {sale.appointment_code}</span>}
        </div>
      ),
    },
    {
      header: 'Total',
      cell: (sale) => (
        <div key={`total-${sale.id}`}>
          <span className={`block text-sm font-semibold tabular-nums ${sale.status === 'void' ? 'text-slate-500 line-through' : 'text-slate-800'}`}>{money(sale.total, sale.currency)}</span>
          {sale.balance > 0 && sale.status !== 'void' && !sale.deposit_outcome && <span className="block text-xs font-semibold text-amber-700 tabular-nums">Falta {money(sale.balance, sale.currency)}</span>}
          {sale.refunded > 0 && sale.status !== 'void' && <span className="block text-xs font-semibold text-rose-700 tabular-nums">Devuelto {money(sale.refunded, sale.currency)}</span>}
        </div>
      ),
    },
    {
      header: 'Comprobante',
      cell: (sale) => (
        <div key={`invoice-${sale.id}`}>
          <span className="block text-sm text-slate-700 tabular-nums">{sale.invoice_number ?? '—'}</span>
          {sale.invoice_label && <span className="block text-xs text-slate-500">{sale.invoice_label}</span>}
        </div>
      ),
    },
    {
      header: 'Estado',
      cell: (sale) => (
        <Badge key={`status-${sale.id}`} data-status={sale.status} tone={SALE_BADGES[sale.status]} nowrap>
          {sale.status_label}
        </Badge>
      ),
    },
    {
      header: 'Acciones',
      cell: (sale) => (
        <button key={`actions-${sale.id}`} title={sale.unbilled ? 'Cobrar la cita' : `Ver la venta ${sale.code}`} onClick={() => (sale.unbilled ? setCharging(sale) : setViewing(sale.id))} className="p-1.5 text-slate-500 rounded-lg hover:text-brand-ink hover:bg-slate-100 transition-colors">
          <Eye size={16} />
        </button>
      ),
    },
  ];

  return (
    <div className="space-y-6 mb-8">
      <ErrorAlert message={error} />

      <DataTable<SaleRow>
        title="Ventas"
        primaryActionLabel="Nueva venta"
        onPrimaryAction={hasModule('pos') && can('pos.view') && can('pos.create') ? () => router.push('/pos') : undefined}
        tabs={[
          ...VIEWS.map((v) => ({ id: v.id, label: v.label, count: page?.counts[v.id] })),
          ...(page?.unbilled_tab || showUnbilled ? [{ id: 'unbilled', label: 'Atendidas sin cobrar', count: page?.counts.unbilled }] : []),
        ]}
        activeTab={view}
        onTabChange={setView}
        searchTerm={searchTerm}
        onSearchChange={setSearchTerm}
        filterConfigs={filterConfigs}
        filterValues={filters}
        onFilterChange={(id, value) => setFilters((values) => ({ ...values, [id]: value }))}
        dateFilters={[{ id: 'created_at', label: 'Fecha', value: (s) => s.created_at }]}
        initialDateValues={initialRange}
        initialFiltersOpen={Boolean(initialRange || initial?.item_type || initial?.branch_id)}
        sortOptions={[
          { id: 'created_at', label: 'Fecha', type: 'date', value: (s) => s.created_at },
          { id: 'total', label: 'Total', type: 'number', value: (s) => s.total },
          { id: 'balance', label: 'Saldo por cobrar', type: 'number', value: (s) => s.balance },
          { id: 'customer', label: vocab.client, value: (s) => s.customer?.name },
          { id: 'status', label: 'Estado', value: (s) => s.status_label },
        ]}
        columns={columns}
        data={rows}
        server={list.server}
        exportTitle={showUnbilled ? 'Atendidas sin cobrar' : 'Ventas'}
        exportScreen="sales"
        exportColumns={exportColumns}
        getItemKey={(s) => s.id}
        entityLabel={list.server.total === 1 ? 'venta' : 'ventas'}
        metricCards={metricCards}
      />

      {page && page.counts.all === 0 && page.counts.unbilled === 0 && (
        <p className="text-sm text-slate-500 px-1">Aún no hay ventas. Una venta nace al cobrar una cita: ábrela desde la agenda y usa "Cobrar".</p>
      )}

      <SaleDetailPanel saleId={viewing} onClose={() => setViewing(null)} onChanged={load} />
      <ChargePanel appointmentId={charging?.appointment_id ?? null} appointmentCode={charging?.appointment_code ?? undefined} onClose={() => setCharging(null)} onChanged={load} />
    </div>
  );
}
