'use client';

import Badge from '@/app/components/common/Badge';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { useCallback, useEffect, useState } from 'react';
import { BadgeCheck, CalendarX2, Edit2, Send, TicketPercent, Trash2 } from 'lucide-react';
import { DataTable, type Column, type ExportColumn, type FilterConfig, type MetricCardItem } from '@/app/components/ui/table/DataTable';
import styles from '@/app/components/ui/table/DataTable.module.css';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { formatDay } from '@/app/components/ui/table/dateFilters';
import { money } from '@/features/sales/sales';
import type { CuponesSchemas } from '@/types/panel';
import FormCoupon from './FormCoupon';
import CouponDetail from './CouponDetail';

type Coupon = CuponesSchemas['Coupon'];
import Can from '@/app/components/common/Can';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary, type Vocabulary } from '@/hooks/useVocabulary';

const STATES: Record<Coupon['state'], { label: string; badge: string }> = {
  valid: { label: 'Vigente', badge: 'bg-emerald-50 text-emerald-600' },
  scheduled: { label: 'Aún no empieza', badge: 'bg-sky-50 text-sky-700' },
  expired: { label: 'Vencido', badge: 'bg-slate-100 text-slate-600' },
  used_up: { label: 'Agotado', badge: 'bg-amber-50 text-amber-700' },
  inactive: { label: 'Desactivado', badge: 'bg-slate-100 text-slate-600' },
};

const VIEWS = [
  { id: 'all', label: 'Todos' },
  { id: 'valid', label: 'Vigentes' },
  { id: 'scheduled', label: 'Programados' },
  { id: 'closed', label: 'Ya no valen' },
];

const isClosed = (coupon: Coupon) => coupon.state !== 'valid' && coupon.state !== 'scheduled';
const benefitOf = (coupon: Coupon) => (coupon.discount_type === 'percent' ? `${coupon.discount_value} %` : money(coupon.discount_value));
type CouponOptions = { services: CuponesSchemas['CouponOption'][]; branches: CuponesSchemas['CouponOption'][] };

const limitsOf = (coupon: Coupon, options: CouponOptions, vocab: Vocabulary) => {
  const names = (ids: string[] | undefined, list: CuponesSchemas['CouponOption'][]) => (ids ?? []).map((id) => list.find((o) => o.id === id)?.name).filter(Boolean).join(', ');

  return [
    coupon.per_customer_limit ? (coupon.per_customer_limit === 1 ? `Una vez por ${vocab.client.toLowerCase()}` : `${coupon.per_customer_limit} veces por ${vocab.client.toLowerCase()}`) : null,
    coupon.new_customers_only ? `Solo ${vocab.clients.toLowerCase()} ${vocab.pick('client', 'nuevos', 'nuevas')}` : null,
    coupon.service_ids?.length ? `Solo ${names(coupon.service_ids, options.services)}` : null,
    coupon.branch_ids?.length ? `En ${names(coupon.branch_ids, options.branches)}` : null,
  ].filter(Boolean).join(' · ');
};

const iconButton ='p-1.5 text-slate-500 rounded-lg transition-colors';

export default function CouponsTable() {
  const [coupons, setCoupons] = useState<Coupon[] | null>(null);
  const [options, setOptions] = useState<CouponOptions>({ services: [], branches: [] });
  const [view, setView] = useState('all');
  const [searchTerm, setSearchTerm] = useState('');
  const [filters, setFilters] = useState<Record<string, string>>({ type: '' });
  const [formOpen, setFormOpen] = useState(false);
  const [editing, setEditing] = useState<Coupon | null>(null);
  const { can } = useAuth();
  const vocab = useVocabulary();
  const canEdit = can('coupons.edit');
  const [deleting, setDeleting] = useState<Coupon | null>(null);
  const [viewing, setViewing] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = useCallback(() => {
    api.get<CuponesSchemas['CouponsList']>('/coupons')
      .then((res) => { setCoupons(res.data.coupons); setOptions({ services: res.data.services ?? [], branches: res.data.branches ?? [] }); setError(''); })
      .catch((err) => setError(apiError(err, 'No se pudieron cargar los cupones.')));
  }, []);

  useEffect(() => { load(); }, [load]);

  const all = coupons ?? [];
  const term = searchTerm.trim().toLowerCase();

  const rows = all.filter((coupon) =>
    (view === 'all' || (view === 'closed' ? isClosed(coupon) : coupon.state === view)) &&
    (!filters.type || coupon.discount_type === filters.type) &&
    (!term || `${coupon.code} ${coupon.description ?? ''}`.toLowerCase().includes(term)),
  );

  const remove = async () => {
    if (!deleting) return;

    try {
      setBusy(true);
      setError('');
      const res = await api.delete<CuponesSchemas['CouponDeleted']>(`/coupons/${deleting.id}`);
      setNotice(res.data?.deactivated ? `${deleting.code} ya se usó en ventas: se desactivó en lugar de eliminarse.` : `${deleting.code} se eliminó.`);
      load();
    } catch (err) {
      setError(apiError(err, 'No se pudo eliminar el cupón.'));
    } finally {
      setBusy(false);
      setDeleting(null);
    }
  };

  const open = (coupon: Coupon | null) => { setError(''); setNotice(''); setEditing(coupon); setFormOpen(true); };

  const filterConfigs: FilterConfig[] = [
    { id: 'type', label: 'Descuento', type: 'select', options: [{ label: 'Porcentaje', value: 'percent' }, { label: 'Monto fijo', value: 'amount' }] },
  ];

  const metricCards: MetricCardItem[] = [
    {
      title: 'Vigentes',
      value: all.filter((c) => c.state === 'valid').length,
      icon: <BadgeCheck size={18} />,
      iconColorClass: 'text-emerald-600',
      borderColorClass: view === 'valid' ? 'border-emerald-500 ring-2 ring-emerald-500/20' : 'hover:border-slate-300',
      onClick: () => setView(view === 'valid' ? 'all' : 'valid'),
    },
    {
      title: 'Veces usados',
      value: all.reduce((sum, c) => sum + c.used_count, 0),
      icon: <TicketPercent size={18} />,
      iconColorClass: 'text-brand-accent',
      borderColorClass: view === 'all' ? 'border-brand-accent ring-2 ring-brand-accent/20' : 'hover:border-slate-300',
      onClick: () => setView('all'),
    },
    {
      title: 'Ya no valen',
      value: all.filter(isClosed).length,
      icon: <CalendarX2 size={18} />,
      iconColorClass: 'text-slate-500',
      borderColorClass: view === 'closed' ? 'border-slate-500 ring-2 ring-slate-500/20' : 'hover:border-slate-300',
      onClick: () => setView(view === 'closed' ? 'all' : 'closed'),
    },
  ];

  const columns: Column<Coupon>[] = [
    {
      header: 'Cupón',
      cell: (coupon) => (
        <div key={`code-${coupon.id}`} className="flex items-center gap-3">
          <span className="p-2 rounded-lg shrink-0 bg-brand-soft/20 text-brand-ink"><TicketPercent size={16} /></span>
          <div>
            {canEdit ? (
              <button type="button" data-edit={coupon.code} onClick={() => open(coupon)} className={`${styles.customerName} hover:text-brand-accent transition-colors text-left tracking-wide`}>
                {coupon.code}
              </button>
            ) : (
              <span className={`${styles.customerName} tracking-wide`}>{coupon.code}</span>
            )}
            <span className="block text-xs text-slate-500">{coupon.description || 'Sin descripción'}</span>
          </div>
        </div>
      ),
    },
    {
      header: 'Descuenta',
      cell: (coupon) => (
        <div key={`benefit-${coupon.id}`}>
          <span className="block text-sm font-semibold text-slate-800">{benefitOf(coupon)}</span>
          <span className="block text-xs text-slate-500">{coupon.min_purchase > 0 ? `Desde ${money(coupon.min_purchase)}` : 'Sin compra mínima'}</span>
        </div>
      ),
    },
    {
      header: 'Vigencia',
      cell: (coupon) => (
        <span key={`validity-${coupon.id}`} className="text-sm text-slate-700">
          {!coupon.starts_on && !coupon.ends_on
            ? 'Siempre'
            : `${coupon.starts_on ? formatDay(coupon.starts_on) : 'Desde ya'} – ${coupon.ends_on ? formatDay(coupon.ends_on) : 'sin fin'}`}
        </span>
      ),
    },
    {
      header: 'Usos',
      cell: (coupon) => (
        <span key={`uses-${coupon.id}`} className="text-sm text-slate-700 tabular-nums">
          <button type="button" data-open-uses={coupon.code} onClick={() => setViewing(coupon.id)} className="font-semibold text-brand-accent hover:text-brand-ink">{coupon.used_count} de {coupon.max_uses ?? '∞'}</button>
          {limitsOf(coupon, options, vocab) && <span className="block text-xs text-slate-500">{limitsOf(coupon, options, vocab)}</span>}
        </span>
      ),
    },
    {
      header: 'Estado',
      cell: (coupon) => (
        <Badge key={`state-${coupon.id}`} data-state={coupon.state} tone={STATES[coupon.state].badge} nowrap>
          {STATES[coupon.state].label}
        </Badge>
      ),
    },
    {
      header: 'Acciones',
      cell: (coupon) => (
        <div key={`actions-${coupon.id}`} className="flex items-center gap-1">
          <button type="button" data-detail={coupon.code} title={`Usos y envíos de ${coupon.code}`} onClick={() => setViewing(coupon.id)} className={`${iconButton} hover:text-brand-ink hover:bg-slate-100`}>
            <Send size={16} />
          </button>
          <Can permission="coupons.edit" what="editar cupones"><button title={`Editar ${coupon.code}`} onClick={() => open(coupon)} className={`${iconButton} hover:text-brand-ink hover:bg-slate-100`}>
            <Edit2 size={16} />
          </button></Can>
          <Can permission="coupons.delete" what="eliminar cupones"><button data-delete={coupon.code} title={`Eliminar ${coupon.code}`} onClick={() => { setError(''); setNotice(''); setDeleting(coupon); }} className={`${iconButton} hover:text-red-600 hover:bg-red-50`}>
            <Trash2 size={16} />
          </button></Can>
        </div>
      ),
    },
  ];

  const exportColumns: ExportColumn<Coupon>[] = [
    { header: 'Código', value: (c) => c.code },
    { header: 'Descripción', value: (c) => c.description },
    { header: 'Tipo de descuento', value: (c) => (c.discount_type === 'percent' ? 'Porcentaje' : 'Monto fijo') },
    { header: 'Descuento (%)', type: 'number', value: (c) => (c.discount_type === 'percent' ? c.discount_value : null) },
    { header: 'Descuento (monto)', type: 'money', value: (c) => (c.discount_type === 'amount' ? c.discount_value : null) },
    { header: 'Compra mínima', type: 'money', value: (c) => c.min_purchase },
    { header: 'Desde', type: 'date', value: (c) => c.starts_on },
    { header: 'Hasta', type: 'date', value: (c) => c.ends_on },
    { header: 'Veces usado', type: 'number', value: (c) => c.used_count },
    { header: 'Usos permitidos', value: (c) => c.max_uses ?? 'Sin límite' },
    { header: 'Estado', value: (c) => STATES[c.state].label },
    { header: 'Registrado', type: 'date', value: (c) => c.created_at },
  ];

  return (
    <div className="space-y-6 mb-8">
      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />

      <DataTable<Coupon>
        title="Cupones"
        primaryActionLabel="Nuevo cupón"
        onPrimaryAction={() => open(null)} primaryPermission="coupons.create"
        tabs={VIEWS.map((v) => ({ id: v.id, label: v.label, count: v.id === 'all' ? all.length : all.filter((c) => (v.id === 'closed' ? isClosed(c) : c.state === v.id)).length }))}
        activeTab={view}
        onTabChange={setView}
        searchTerm={searchTerm}
        onSearchChange={setSearchTerm}
        filterConfigs={filterConfigs}
        filterValues={filters}
        onFilterChange={(id, value) => setFilters((current) => ({ ...current, [id]: value }))}
        dateFilters={[{ id: 'ends_on', label: 'Vence', future: true, value: (c) => c.ends_on }]}
        sortOptions={[
          { id: 'created_at', label: 'Fecha de registro', type: 'date', value: (c) => c.created_at },
          { id: 'code', label: 'Código', value: (c) => c.code },
          { id: 'used', label: 'Veces usado', type: 'number', value: (c) => c.used_count },
          { id: 'ends_on', label: 'Vencimiento', type: 'date', value: (c) => c.ends_on },
        ]}
        columns={columns}
        data={rows}
        exportTitle="Cupones"
        exportScreen="coupons"
        exportColumns={exportColumns}
        getItemKey={(c) => c.id}
        entityLabel={rows.length === 1 ? 'cupón' : 'cupones'}
        metricCards={metricCards}
      />

      {coupons && all.length === 0 && (
        <p className="text-sm text-slate-500 px-1">Aún no hay cupones. Crea uno con "Nuevo cupón" y {vocab.pick('client', 'el', 'la')} {vocab.client.toLowerCase()} lo dice al pagar: se escribe en el campo "Cupón" al cobrar.</p>
      )}

      <FormCoupon isOpen={formOpen} onClose={() => setFormOpen(false)} initialData={editing} onSaved={load} services={options.services} branches={options.branches} />

      <CouponDetail couponId={viewing} onClose={() => setViewing(null)} onChanged={load} />

      <AppModal
        isOpen={deleting !== null}
        type="confirm"
        variant="danger"
        title={`¿Eliminar ${deleting?.code ?? ''}?`}
        message="Si ya se usó en alguna venta no se elimina: se desactiva para conservar su historia."
        confirmText="Sí, eliminar"
        cancelText="Cancelar"
        isLoading={busy}
        onConfirm={remove}
        onClose={() => setDeleting(null)}
      />
    </div>
  );
}
