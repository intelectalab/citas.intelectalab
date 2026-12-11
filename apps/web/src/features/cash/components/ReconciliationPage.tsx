'use client';

import Badge from '@/app/components/common/Badge';
import BackLink from '@/app/components/common/BackLink';
import Button from '@/app/components/common/Button';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { DataTable, type Column, type ExportColumn, type FilterConfig, type MetricCardItem } from '@/app/components/ui/table/DataTable';
import { useCallback, useEffect, useMemo, useState } from 'react';
import Link from 'next/link';
import { CheckCircle2, Landmark, RotateCcw, Scale } from 'lucide-react';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { money, momentOf } from '@/features/sales/sales';
import type { VentasSchemas } from '@/types/panel';

type ReconciliationData = VentasSchemas['Reconciliation'];
type Row = VentasSchemas['ReconciliationPayment'];

const cleanAmount = (text: string) => {
  const [whole, ...rest] = text.replace(',', '.').replace(/[^\d.]/g, '').split('.');
  return rest.length ? `${whole}.${rest.join('').slice(0, 2)}` : whole;
};

const isoDay = (date: Date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;

export default function ReconciliationPage() {
  const [data, setData] = useState<ReconciliationData | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [tab, setTab] = useState('pending');
  const [searchTerm, setSearchTerm] = useState('');
  const [filters, setFilters] = useState<Record<string, string>>({ method: '', branch: '' });

  const [editing, setEditing] = useState<Row | null>(null);
  const [received, setReceived] = useState('');
  const [isFee, setIsFee] = useState(true);
  const [note, setNote] = useState('');
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState('');

  const load = useCallback(() => {
    const today = new Date();
    const from = new Date(today.getFullYear(), today.getMonth(), today.getDate() - 90);
    api.get<ReconciliationData>('/cash/reconciliation', { params: { status: 'all', from: isoDay(from), to: isoDay(today) } })
      .then((res) => { setData(res.data); setError(''); })
      .catch((err) => setError(apiError(err, 'No se pudieron cargar los pagos para conciliar.')));
  }, []);

  useEffect(() => { load(); }, [load]);

  const payments = useMemo(() => data?.payments ?? [], [data]);
  const canEdit = Boolean(data?.can_edit);
  const term = searchTerm.trim().toLowerCase();

  const inTab = (row: Row) => tab === 'all'
    || (tab === 'pending' && !row.reconciled)
    || (tab === 'reconciled' && row.reconciled)
    || (tab === 'difference' && row.reconciled && (row.difference ?? 0) !== 0);

  const rows = payments.filter((row) =>
    inTab(row)
    && (!filters.method || row.method === filters.method)
    && (!filters.branch || row.branch === filters.branch)
    && (!term || [row.sale_code, row.customer, row.reference, row.method_label, row.provider].some((v) => (v ?? '').toLowerCase().includes(term))));

  const count = (key: string) => payments.filter((row) => key === 'all'
    || (key === 'pending' && !row.reconciled)
    || (key === 'reconciled' && row.reconciled)
    || (key === 'difference' && row.reconciled && (row.difference ?? 0) !== 0)).length;

  const tabs = (data?.statuses ?? []).map((s) => ({ id: s.value, label: s.label, count: count(s.value) }));

  const filterConfigs: FilterConfig[] = [
    { id: 'method', label: 'Medio de pago', type: 'select', options: (data?.methods ?? []).map((m) => ({ label: m.label, value: m.value })) },
    ...((data?.branches.length ?? 0) > 1 ? [{ id: 'branch', label: 'Sede', type: 'select' as const, options: (data?.branches ?? []).map((b) => ({ label: b.name, value: b.name })) }] : []),
  ];

  const main = data?.currency;
  const sum = (list: Row[], pick: (row: Row) => number) => list.filter((row) => row.currency === main).reduce((total, row) => total + pick(row), 0);
  const pendingRows = payments.filter((row) => !row.reconciled);
  const metricCards: MetricCardItem[] = data ? [
    { title: 'Por conciliar', value: money(sum(pendingRows, (r) => r.net), main), icon: <Scale size={18} />, hint: `${pendingRows.length} ${pendingRows.length === 1 ? 'pago' : 'pagos'} sin revisar contra el banco o el POS` },
    { title: 'Comisiones', value: money(sum(payments, (r) => r.fee ?? 0), main), icon: <Landmark size={18} />, hint: 'Lo que cobraron el banco, el POS o la pasarela' },
    { title: 'Diferencias', value: money(sum(payments.filter((r) => r.reconciled), (r) => r.difference ?? 0), main), icon: <CheckCircle2 size={18} />, hint: 'Lo que llegó menos lo que debía llegar', onClick: () => setTab('difference') },
  ] : [];

  const openMark = (row: Row) => {
    setEditing(row);
    setReceived(String(row.received ?? row.net));
    setIsFee(true);
    setNote(row.note ?? '');
    setFormError('');
  };

  const markMany = async (selected: Row[], clear: () => void) => {
    try {
      const res = await api.post<VentasSchemas['ReconciliationSaved']>('/cash/reconciliation', { payment_ids: selected.filter((r) => !r.reconciled).map((r) => r.id) });
      setNotice(`Listo: ${res.data.count === 1 ? 'un pago quedó conciliado' : `${res.data.count} pagos quedaron conciliados`} con el monto esperado.`);
      clear();
      load();
    } catch (err) {
      setError(apiError(err, 'No se pudieron marcar los pagos.'));
    }
  };

  const unmark = async (ids: string[], clear?: () => void) => {
    try {
      const res = await api.post<VentasSchemas['ReconciliationSaved']>('/cash/reconciliation/undo', { payment_ids: ids });
      setNotice(`Listo: ${res.data.count === 1 ? 'el pago volvió' : `${res.data.count} pagos volvieron`} a «Por conciliar».`);
      clear?.();
      load();
    } catch (err) {
      setError(apiError(err, 'No se pudo quitar la conciliación.'));
    }
  };

  const saveOne = async () => {
    if (!editing) return;
    const amount = Number(received);
    if (!received || Number.isNaN(amount)) { setFormError('Escribe cuánto llegó al banco o al POS.'); return; }
    const fee = isFee && amount < editing.amount ? Math.round((editing.amount - amount) * 100) / 100 : null;
    try {
      setSaving(true);
      setFormError('');
      await api.post<VentasSchemas['ReconciliationSaved']>('/cash/reconciliation', { payment_ids: [editing.id], received: amount, fee, note: note.trim() || null });
      setNotice('Listo: el pago quedó conciliado.');
      setEditing(null);
      load();
    } catch (err) {
      setFormError(apiError(err, 'No se pudo conciliar el pago.'));
    } finally {
      setSaving(false);
    }
  };

  const columns: Column<Row>[] = [
    {
      header: 'Pago',
      sortId: 'at',
      cell: (row) => (
        <div className="min-w-0">
          <span className="block text-sm font-semibold text-slate-800">{row.method_label}{row.provider ? ` · ${row.provider}` : ''}</span>
          <span className="block text-xs text-slate-500">{momentOf(row.at)}{row.reference ? ` · Op. ${row.reference}` : ''}</span>
        </div>
      ),
    },
    {
      header: 'Venta',
      cell: (row) => (
        <div className="min-w-0">
          {row.sale_id ? <Link href={`/sales?venta=${row.sale_id}`} className="block text-sm font-semibold text-brand-accent hover:underline">{row.sale_code ?? 'Ver venta'}</Link> : <span className="text-sm text-slate-500">—</span>}
          <span className="block text-xs text-slate-500">{[row.customer, row.branch].filter(Boolean).join(' · ')}</span>
        </div>
      ),
    },
    { header: 'Monto', sortId: 'amount', cell: (row) => <span className="text-sm font-semibold tabular-nums text-slate-800">{money(row.amount, row.currency)}</span> },
    { header: 'Comisión', cell: (row) => <span className="text-sm tabular-nums text-slate-600">{row.fee !== null ? money(row.fee, row.currency) : '—'}</span> },
    { header: 'Neto', cell: (row) => <span className="text-sm font-bold tabular-nums text-brand-ink" data-net={row.id}>{money(row.net, row.currency)}</span> },
    {
      header: 'Estado',
      cell: (row) => row.reconciled ? (
        <div>
          <Badge tone={(row.difference ?? 0) === 0 ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-800'} bold>
            {(row.difference ?? 0) === 0 ? 'Conciliado' : `Diferencia ${money(row.difference ?? 0, row.currency)}`}
          </Badge>
          <span className="block text-xs text-slate-500 mt-1">{row.reconciled_by ?? ''}{row.note ? ` · ${row.note}` : ''}</span>
        </div>
      ) : <Badge tone="bg-slate-100 text-slate-600" bold>Por conciliar</Badge>,
    },
    {
      header: '',
      cell: (row) => !canEdit ? null : row.reconciled ? (
        <button type="button" data-unmark={row.id} onClick={() => unmark([row.id])} className="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-semibold text-slate-700 border border-slate-200 rounded-lg hover:bg-slate-50 transition-colors">
          <RotateCcw size={12} /> Quitar
        </button>
      ) : (
        <button type="button" data-mark={row.id} onClick={() => openMark(row)} className="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-bold text-white bg-brand rounded-lg hover:bg-brand-hover transition-colors">
          <CheckCircle2 size={12} /> Conciliar
        </button>
      ),
    },
  ];

  const exportColumns: ExportColumn<Row>[] = [
    { header: 'Fecha', value: (row) => momentOf(row.at) },
    { header: 'Medio', value: (row) => row.method_label },
    { header: 'Operación', value: (row) => row.reference ?? '' },
    { header: 'Venta', value: (row) => row.sale_code ?? '' },
    { header: 'Cliente', value: (row) => row.customer ?? '' },
    { header: 'Sede', value: (row) => row.branch ?? '' },
    { header: 'Moneda', value: (row) => row.currency },
    { header: 'Monto', value: (row) => row.amount },
    { header: 'Comisión', value: (row) => row.fee ?? '' },
    { header: 'Neto', value: (row) => row.net },
    { header: 'Llegó', value: (row) => row.received ?? '' },
    { header: 'Diferencia', value: (row) => row.difference ?? '' },
    { header: 'Estado', value: (row) => (row.reconciled ? 'Conciliado' : 'Por conciliar') },
  ];

  const receivedNumber = Number(received);
  const preview = editing && received && !Number.isNaN(receivedNumber) ? Math.round((receivedNumber - (isFee && receivedNumber < editing.amount ? receivedNumber : editing.net)) * 100) / 100 : null;

  return (
    <div className="space-y-6 mb-8">
      <div>
        <BackLink href="/cash">Caja</BackLink>
        <h1 className="text-2xl font-bold text-brand-ink mt-2">Conciliar pagos</h1>
        <p className="text-sm text-slate-500 mt-1">
          Revisa que los pagos con tarjeta, transferencia, Yape, Plin y en línea de verdad llegaron a tu banco o a tu POS. Márcalos como conciliados y anota si llegó menos por la comisión.
        </p>
      </div>

      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />

      {data && data.summary.length > 0 && (
        <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3" data-reconcile-summary>
          {data.summary.map((s) => (
            <div key={`${s.method}-${s.currency}`} className="rounded-2xl border border-slate-200 bg-white px-4 py-3">
              <span className="block text-sm font-bold text-brand-ink">{s.method_label}{s.currency !== main ? ` · ${s.currency}` : ''}</span>
              <span className="block text-xs text-slate-500">{s.reconciled_count} de {s.count} conciliados</span>
              <dl className="grid grid-cols-3 gap-2 mt-2 text-xs">
                <div><dt className="text-slate-500">Cobrado</dt><dd className="font-bold tabular-nums text-slate-800">{money(s.amount, s.currency)}</dd></div>
                <div><dt className="text-slate-500">Comisión</dt><dd className="font-bold tabular-nums text-slate-800">{money(s.fees, s.currency)}</dd></div>
                <div><dt className="text-slate-500">Neto</dt><dd className="font-bold tabular-nums text-brand-ink">{money(s.net, s.currency)}</dd></div>
              </dl>
              {s.difference !== 0 && <span className="block text-xs font-semibold text-amber-800 mt-2">Diferencia: {money(s.difference, s.currency)}</span>}
            </div>
          ))}
        </div>
      )}

      <DataTable<Row>
        title="Pagos para conciliar"
        tabs={tabs}
        activeTab={tab}
        onTabChange={setTab}
        searchTerm={searchTerm}
        onSearchChange={setSearchTerm}
        filterConfigs={filterConfigs}
        filterValues={filters}
        onFilterChange={(id, value) => setFilters((current) => ({ ...current, [id]: String(value ?? '') }))}
        columns={columns}
        data={rows}
        getItemKey={(row) => row.id}
        entityLabel="pagos"
        metricCards={metricCards}
        exportTitle="Conciliación de pagos"
        exportScreen="reconciliation"
        exportColumns={exportColumns}
        dateFilters={[{ id: 'at', label: 'Fecha', value: (row) => row.at }]}
        sortOptions={[
          { id: 'at', label: 'Fecha', type: 'date', value: (row) => row.at },
          { id: 'amount', label: 'Monto', type: 'number', value: (row) => row.amount },
        ]}
        selectionActions={canEdit ? (selected, clear) => (
          <div className="flex flex-wrap gap-2">
            {selected.some((r) => !r.reconciled) && (
              <button type="button" data-bulk-mark onClick={() => markMany(selected, clear)} className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg border border-emerald-200 text-emerald-700 hover:bg-emerald-50 transition-colors">
                <CheckCircle2 size={14} /> Marcar como conciliados
              </button>
            )}
            {selected.some((r) => r.reconciled) && (
              <button type="button" data-bulk-unmark onClick={() => unmark(selected.filter((r) => r.reconciled).map((r) => r.id), clear)} className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50 transition-colors">
                <RotateCcw size={14} /> Quitar la conciliación
              </button>
            )}
          </div>
        ) : undefined}
      />

      <FormDrawer isOpen={Boolean(editing)} onClose={() => setEditing(null)} title="Conciliar pago" subtitle={editing ? `${editing.method_label} · ${money(editing.amount, editing.currency)}` : ''} icon={<Scale size={20} />}>
        {editing && (
          <div className="flex flex-col h-full justify-between">
            <div className="space-y-5 overflow-y-auto flex-1 pr-1 pb-4">
              <dl className="grid grid-cols-3 gap-2 text-sm">
                <div className="rounded-xl border border-slate-200 px-3 py-2"><dt className="text-xs text-slate-500">Cobrado</dt><dd className="font-bold tabular-nums">{money(editing.amount, editing.currency)}</dd></div>
                <div className="rounded-xl border border-slate-200 px-3 py-2"><dt className="text-xs text-slate-500">Comisión</dt><dd className="font-bold tabular-nums">{editing.fee !== null ? money(editing.fee, editing.currency) : 'Sin dato'}</dd></div>
                <div className="rounded-xl border border-slate-200 px-3 py-2"><dt className="text-xs text-slate-500">Debe llegar</dt><dd className="font-bold tabular-nums text-brand-ink">{money(editing.net, editing.currency)}</dd></div>
              </dl>

              <div>
                <label className={labelClass} htmlFor="reconcile-received">¿Cuánto llegó al banco o al POS?</label>
                <input id="reconcile-received" inputMode="decimal" className={inputClass} value={received} onChange={(e) => setReceived(cleanAmount(e.target.value))} />
              </div>

              {receivedNumber > 0 && receivedNumber < editing.amount && editing.fee === null && (
                <div className="flex gap-2" role="radiogroup" aria-label="Por qué llegó menos">
                  <button type="button" role="radio" aria-checked={isFee} data-why="fee" onClick={() => setIsFee(true)} className={`px-3 py-1.5 text-xs font-semibold rounded-lg border ${isFee ? 'border-brand bg-brand-soft/15 text-brand-ink' : 'border-slate-200 text-slate-600'}`}>Es la comisión</button>
                  <button type="button" role="radio" aria-checked={!isFee} data-why="difference" onClick={() => setIsFee(false)} className={`px-3 py-1.5 text-xs font-semibold rounded-lg border ${!isFee ? 'border-brand bg-brand-soft/15 text-brand-ink' : 'border-slate-200 text-slate-600'}`}>Falta dinero</button>
                </div>
              )}

              {preview !== null && (
                <p className={`text-sm rounded-xl px-4 py-3 border ${preview === 0 ? 'text-emerald-700 bg-emerald-50 border-emerald-100' : 'text-amber-800 bg-amber-50 border-amber-100'}`} data-reconcile-preview>
                  {preview === 0
                    ? (isFee && receivedNumber < editing.amount && editing.fee === null ? `Cuadra: la comisión fue de ${money(editing.amount - receivedNumber, editing.currency)}.` : 'Cuadra con lo que debía llegar.')
                    : `Hay una diferencia de ${money(preview, editing.currency)} ${preview < 0 ? '(llegó menos)' : '(llegó más)'}.`}
                </p>
              )}

              <div>
                <label className={labelClass} htmlFor="reconcile-note">Nota (opcional)</label>
                <input id="reconcile-note" maxLength={300} placeholder="Por ejemplo: abono del 12 en el BCP" className={inputClass} value={note} onChange={(e) => setNote(e.target.value)} />
              </div>

              <ErrorAlert message={formError} />
            </div>

            <div className="flex items-center justify-end gap-3 pt-4 border-t border-slate-100">
              <Button type="button" variant="secondary" onClick={() => setEditing(null)}>Cancelar</Button>
              <Button type="button" variant="primary" data-submit="reconcile" disabled={saving} onClick={saveOne}>{saving ? 'Guardando...' : 'Marcar como conciliado'}</Button>
            </div>
          </div>
        )}
      </FormDrawer>
    </div>
  );
}
