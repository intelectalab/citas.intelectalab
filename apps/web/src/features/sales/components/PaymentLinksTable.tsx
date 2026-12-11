'use client';

import Badge from '@/app/components/common/Badge';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { useCallback, useEffect, useState } from 'react';
import { Ban, CheckCircle2, Clock, Copy, Link2, TimerOff } from 'lucide-react';
import { DataTable, type Column, type ExportColumn, type FilterConfig, type MetricCardItem } from '@/app/components/ui/table/DataTable';
import styles from '@/app/components/ui/table/DataTable.module.css';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { CustomerLink } from '@/app/components/common/PersonLink';
import { api } from '@/lib/axios';
import type { VentasSchemas } from '@/types/panel';
import { apiError } from '@/features/appointments/appointments';
import { money, momentOf } from '../sales';
import SaleDetailPanel from './SaleDetailPanel';
import { useVocabulary } from '@/hooks/useVocabulary';

type LinkRow = VentasSchemas['PaymentLinkRow'];

const BADGES: Record<string, string> = {
  pending: 'bg-amber-50 text-amber-800',
  paid: 'bg-emerald-50 text-emerald-700',
  expired: 'bg-slate-100 text-slate-600',
  cancelled: 'bg-slate-100 text-slate-600',
  failed: 'bg-rose-50 text-rose-700',
};

const VIEWS = [
  { id: 'all', label: 'Todos' },
  { id: 'pending', label: 'Esperando pago' },
  { id: 'paid', label: 'Pagados' },
  { id: 'expired', label: 'Vencidos' },
  { id: 'closed', label: 'Anulados o rechazados' },
];

const inView = (link: LinkRow, view: string) => view === 'all' || (view === 'closed' ? ['cancelled', 'failed'].includes(link.status) : link.status === view);

const normalize = (text: string) => text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

const iconButton = 'p-1.5 text-slate-500 rounded-lg transition-colors';

export default function PaymentLinksTable() {
  const vocab = useVocabulary();
  const [links, setLinks] = useState<LinkRow[] | null>(null);
  const [canCancel, setCanCancel] = useState(false);
  const [view, setView] = useState('all');
  const [searchTerm, setSearchTerm] = useState('');
  const [filters, setFilters] = useState<Record<string, string>>({ purpose: '', branch_id: '' });
  const [viewing, setViewing] = useState<string | null>(null);
  const [cancelling, setCancelling] = useState<LinkRow | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = useCallback(() => {
    api.get<VentasSchemas['PaymentLinksList']>('/payment-links')
      .then((res) => { setLinks(res.data.links); setCanCancel(res.data.can_cancel); setError(''); })
      .catch((err) => setError(apiError(err, 'No se pudieron cargar los links de pago.')));
  }, []);

  useEffect(() => { load(); }, [load]);

  const all = links ?? [];
  const term = normalize(searchTerm.trim());

  const rows = all.filter((link) =>
    inView(link, view) &&
    (!filters.purpose || link.purpose === filters.purpose) &&
    (!filters.branch_id || link.branch_id === filters.branch_id) &&
    (!term || normalize(`${link.description} ${link.sale?.code ?? ''} ${link.customer?.name ?? ''} ${link.by ?? ''}`).includes(term)),
  );

  const copy = async (link: LinkRow) => {
    try {
      await navigator.clipboard.writeText(link.url);
      setNotice('Link copiado. Pégalo en el chat con el cliente.');
    } catch {
      setError('No se pudo copiar. Abre el link y cópialo desde el navegador.');
    }
  };

  const cancel = async () => {
    if (!cancelling) return;

    try {
      setBusy(true);
      setError('');
      await api.post(`/payment-links/${cancelling.id}/cancel`);
      setNotice('El link quedó anulado: ya no se puede pagar.');
      load();
    } catch (err) {
      setError(apiError(err, 'No se pudo anular el link.'));
    } finally {
      setBusy(false);
      setCancelling(null);
    }
  };

  const sumOf = (status: string) => all.filter((l) => l.status === status).reduce((total, l) => total + l.amount, 0);
  const countOf = (status: string) => all.filter((l) => l.status === status).length;

  const metricCards: MetricCardItem[] = [
    {
      title: 'Esperando pago',
      value: `${countOf('pending')} · ${money(sumOf('pending'))}`,
      icon: <Clock size={18} />,
      iconColorClass: 'text-amber-600',
      borderColorClass: view === 'pending' ? 'border-amber-500 ring-2 ring-amber-500/20' : 'hover:border-slate-300',
      onClick: () => setView(view === 'pending' ? 'all' : 'pending'),
    },
    {
      title: 'Pagados',
      value: `${countOf('paid')} · ${money(sumOf('paid'))}`,
      icon: <CheckCircle2 size={18} />,
      iconColorClass: 'text-emerald-600',
      borderColorClass: view === 'paid' ? 'border-emerald-500 ring-2 ring-emerald-500/20' : 'hover:border-slate-300',
      onClick: () => setView(view === 'paid' ? 'all' : 'paid'),
    },
    {
      title: 'Vencidos',
      value: String(countOf('expired')),
      icon: <TimerOff size={18} />,
      iconColorClass: 'text-slate-600',
      borderColorClass: view === 'expired' ? 'border-slate-500 ring-2 ring-slate-500/20' : 'hover:border-slate-300',
      onClick: () => setView(view === 'expired' ? 'all' : 'expired'),
    },
  ];

  const branchOptions = [...new Map(all.filter((l) => l.branch_id).map((l) => [l.branch_id as string, l.branch_name ?? 'Sede'])).entries()].map(([value, label]) => ({ value, label }));

  const filterConfigs: FilterConfig[] = [
    { id: 'purpose', label: 'Para qué', type: 'select', options: [{ value: 'sale', label: 'Venta' }, { value: 'deposit', label: 'Adelanto de reserva' }] },
    ...(branchOptions.length > 1 ? [{ id: 'branch_id', label: 'Sede', type: 'select' as const, options: branchOptions }] : []),
  ];

  const exportColumns: ExportColumn<LinkRow>[] = [
    { header: 'Creado', type: 'datetime', value: (l) => l.created_at },
    { header: 'Creado por', value: (l) => l.by },
    { header: 'Para qué', value: (l) => l.purpose_label },
    { header: 'Detalle', value: (l) => l.description },
    { header: 'Venta', value: (l) => l.sale?.code },
    { header: vocab.client, value: (l) => l.customer?.name },
    { header: 'Sede', value: (l) => l.branch_name },
    { header: 'Estado', value: (l) => l.status_label },
    { header: 'Vence', type: 'datetime', value: (l) => l.expires_at },
    { header: 'Pagado', type: 'datetime', value: (l) => l.paid_at },
    { header: 'Monto', type: 'money', total: true, value: (l) => l.amount },
  ];

  const columns: Column<LinkRow>[] = [
    {
      header: 'Creado',
      cell: (link) => (
        <div key={`at-${link.id}`}>
          <span className="block text-sm text-slate-700">{momentOf(link.created_at)}</span>
          <span className="block text-xs text-slate-500">{link.by ?? '—'}</span>
        </div>
      ),
    },
    {
      header: 'Para qué',
      cell: (link) => (
        <div key={`what-${link.id}`} className="min-w-0 max-w-xs">
          <span className="block text-sm font-semibold text-slate-800">{link.purpose_label}</span>
          <span className="block text-xs text-slate-500 truncate" title={link.description}>
            {link.sale
              ? <button type="button" onClick={() => setViewing(link.sale?.id ?? null)} className={`${styles.customerName} hover:text-brand-accent text-xs`}>{link.sale.code}</button>
              : link.description}
          </span>
        </div>
      ),
    },
    {
      header: vocab.client,
      cell: (link) => (
        <div key={`customer-${link.id}`}>
          {link.customer
            ? <CustomerLink id={link.customer.id} className="text-sm font-semibold text-slate-800">{link.customer.name}</CustomerLink>
            : <span className="text-sm text-slate-500">Sin {vocab.client.toLowerCase()}</span>}
          {link.branch_name && <span className="block text-xs text-slate-500">{link.branch_name}</span>}
        </div>
      ),
    },
    {
      header: 'Monto',
      cell: (link) => <span key={`amount-${link.id}`} className="text-sm font-bold tabular-nums text-slate-800">{money(link.amount, link.currency)}</span>,
    },
    {
      header: 'Estado',
      cell: (link) => (
        <div key={`state-${link.id}`}>
          <Badge data-state={link.status} tone={BADGES[link.status] ?? BADGES.expired} nowrap>{link.status_label}</Badge>
          <span className="block text-xs text-slate-500 mt-1">
            {link.status === 'paid' ? `Pagado ${momentOf(link.paid_at)}` : link.status === 'pending' ? `Vence ${momentOf(link.expires_at)}` : link.cancel_reason ?? ''}
          </span>
        </div>
      ),
    },
    {
      header: 'Acciones',
      cell: (link) => (
        <div key={`actions-${link.id}`} className="flex items-center gap-1">
          {link.status === 'pending' && (
            <button type="button" title="Copiar link" data-copy-link onClick={() => copy(link)} className={`${iconButton} hover:text-brand-ink hover:bg-slate-100`}>
              <Copy size={16} />
            </button>
          )}
          {link.status === 'pending' && canCancel && (
            <button type="button" title="Anular link" data-cancel-link onClick={() => setCancelling(link)} className={`${iconButton} hover:text-rose-600 hover:bg-rose-50`}>
              <Ban size={16} />
            </button>
          )}
        </div>
      ),
    },
  ];

  return (
    <div className="space-y-6 mb-8">
      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />

      <DataTable<LinkRow>
        title="Links de pago"
        tabs={VIEWS.map((v) => ({ id: v.id, label: v.label, count: all.filter((l) => inView(l, v.id)).length }))}
        activeTab={view}
        onTabChange={setView}
        searchTerm={searchTerm}
        onSearchChange={setSearchTerm}
        filterConfigs={filterConfigs}
        filterValues={filters}
        onFilterChange={(id, value) => setFilters((values) => ({ ...values, [id]: value }))}
        dateFilters={[{ id: 'created_at', label: 'Creado', value: (l) => l.created_at }]}
        sortOptions={[
          { id: 'created_at', label: 'Fecha', type: 'date', value: (l) => l.created_at },
          { id: 'amount', label: 'Monto', type: 'number', value: (l) => l.amount },
          { id: 'customer', label: vocab.client, value: (l) => l.customer?.name },
        ]}
        columns={columns}
        data={rows}
        exportTitle="Links de pago"
        exportScreen="payment_links"
        exportColumns={exportColumns}
        getItemKey={(l) => l.id}
        entityLabel={rows.length === 1 ? 'link' : 'links'}
        metricCards={metricCards}
      />

      {links && all.length === 0 && (
        <p className="text-sm text-slate-500 px-1 flex items-center gap-1.5"><Link2 size={14} /> Aún no hay links de pago. Se crean desde el panel de cobro de una venta.</p>
      )}

      <SaleDetailPanel saleId={viewing} onClose={() => setViewing(null)} onChanged={load} />

      <AppModal
        isOpen={cancelling !== null}
        type="confirm"
        variant="danger"
        title="¿Anular este link?"
        message={`El cliente ya no podrá pagar ${cancelling ? money(cancelling.amount, cancelling.currency) : ''} con él. Si lo necesita, crea uno nuevo desde la venta.`}
        confirmText="Sí, anular"
        cancelText="Cancelar"
        isLoading={busy}
        onConfirm={cancel}
        onClose={() => setCancelling(null)}
      />
    </div>
  );
}
