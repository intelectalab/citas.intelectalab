'use client';

import TaxRows from './TaxRows';
import Badge from '@/app/components/common/Badge';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { useEffect, useState } from 'react';
import Link from 'next/link';
import { Ban, Banknote, CreditCard, FileDown, Landmark, Mail, Printer, Receipt, RotateCcw, Smartphone, TicketPercent, Wallet, ShoppingCart } from 'lucide-react';
import { downloadBlob } from '@/app/components/ui/table/exportTable';
import { api } from '@/lib/axios';
import type { VentasSchemas } from '@/types/panel';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Select from '@/app/components/common/Select';
import { PagedList } from '@/app/components/common/Pager';
import { CustomerLink } from '@/app/components/common/PersonLink';
import { apiError } from '@/features/appointments/appointments';
import ChargePanel from './ChargePanel';
import { cleanAmount, money, momentOf, SALE_BADGES, SALE_STAGES, SUNAT_LABELS, type RefundRequest, type SaleDetail, type SalePayment, type SaleRefund } from '../sales';
import { useAuth } from '@/hooks/useAuth';
import { outcomeOf } from '@/features/messages/messages';
import { useVocabulary } from '@/hooks/useVocabulary';
import { cashLabel } from '@/features/sales/cashLabel';

interface SaleDetailPanelProps {
  saleId: string | null;
  onClose: () => void;
  onChanged?: () => void;
}

const sectionTitle = 'text-[11px] font-bold text-slate-500 uppercase tracking-wider';
const cardHead = 'px-5 py-3 bg-slate-50/80 border-b border-slate-100';
const ghostButton = 'flex items-center gap-1.5 px-4 py-2 text-sm font-medium border border-slate-200 rounded-lg text-slate-700 hover:bg-slate-50 transition-colors disabled:opacity-50';

const METHOD_ICONS: Record<string, React.ReactNode> = {
  cash: <Banknote size={16} />,
  card: <CreditCard size={16} />,
  transfer: <Landmark size={16} />,
  yape: <Smartphone size={16} />,
  plin: <Smartphone size={16} />,
};

const chip = (active: boolean) =>
  `flex items-center gap-1.5 px-3.5 py-2 text-sm font-medium rounded-lg border transition-colors ${
    active ? 'bg-brand text-white border-brand' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'
  }`;

export default function SaleDetailPanel({ saleId, onClose, onChanged }: SaleDetailPanelProps) {
  const vocab = useVocabulary();
  const { can } = useAuth();
  const [sale, setSale] = useState<SaleDetail | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [goneAnswer, setGoneAnswer] = useState<boolean | null>(null);
  const [busy, setBusy] = useState(false);
  const [action, setAction] = useState<'' | 'void' | 'refund'>('');
  const [reason, setReason] = useState('');
  const [amount, setAmount] = useState('');
  const [method, setMethod] = useState('cash');
  const [sessionId, setSessionId] = useState('');
  const [charging, setCharging] = useState(false);
  const [rejecting, setRejecting] = useState<string | null>(null);
  const [rejectNotes, setRejectNotes] = useState('');
  const [restock, setRestock] = useState<Record<string, string>>({});

  const load = (id: string) =>
    api.get<VentasSchemas['SaleDetail']>(`/sales/${id}`)
      .then((res) => setSale(res.data))
      .catch((err) => setError(apiError(err, 'No se pudo cargar la venta.')));

  useEffect(() => {
    if (!saleId) return;

    setSale(null);
    setError('');
    setNotice('');
    setAction('');
    setGoneAnswer(null);
    load(saleId);
  }, [saleId]);

  const open = (next: 'void' | 'refund') => {
    setError('');
    setNotice('');
    setReason('');
    setMethod(sale?.refund_suggested ?? (sale?.refund_methods.some((m) => m.value === 'gateway') ? 'gateway' : 'cash'));
    setSessionId('');
    setRestock({});
    setAmount(sale ? sale.refund_available.toFixed(2) : '');
    setAction(action === next ? '' : next);
  };

  const sendReceipt = async () => {
    if (!sale) return;
    try {
      setBusy(true);
      setError('');
      setNotice('');
      const res = await api.post(`/sales/${sale.id}/receipt/send`);
      const outcome = outcomeOf(res.data, 'el comprobante');
      if (outcome.ok) setNotice(outcome.text); else setError(outcome.text);
    } catch (err) {
      setError(apiError(err, 'No se pudo enviar el comprobante.'));
    } finally {
      setBusy(false);
    }
  };

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!sale || !action) return;

    try {
      setBusy(true);
      setError('');
      const res = action === 'void'
        ? await api.post(`/sales/${sale.id}/void`, { reason: reason.trim() })
        : await api.post(`/sales/${sale.id}/refunds`, { amount: Number(amount || 0), method, reason: reason.trim(), cash_session_id: method === 'cash' && sessionId ? sessionId : null, restock: partialRefund ? Object.entries(restock).map(([product_id, quantity]) => ({ product_id, quantity: Number(quantity || 0) })).filter((r) => r.quantity > 0) : [] });
      setSale(res.data);
      setNotice(action === 'void'
        ? 'La venta quedó anulada.'
        : res.status === 202
          ? `La devolución de ${money(Number(amount || 0), sale?.currency)} pasa de ${money(sale.refund_approval_over ?? 0, sale?.currency)}: quedó pedida y otra persona con permiso debe aprobarla.`
          : res.data.refund_notice ?? `Devolución de ${money(Number(amount || 0), sale?.currency)} registrada.`);
      setAction('');
      onChanged?.();
    } catch (err) {
      setError(apiError(err, action === 'void' ? 'No se pudo anular la venta.' : 'No se pudo registrar la devolución.'));
      if ((err as { response?: { status?: number } }).response?.status === 409) {
        setAction('');
        load(sale.id);
      }
    } finally {
      setBusy(false);
    }
  };

  const reviewRequest = async (request: RefundRequest, approve: boolean) => {
    if (!sale) return;
    if (!approve && !rejectNotes.trim()) {
      setError('Escribe por qué no apruebas la devolución.');
      return;
    }
    try {
      setBusy(true);
      setError('');
      setNotice('');
      const res = await api.post(`/refund-requests/${request.id}/${approve ? 'approve' : 'reject'}`, approve ? {} : { notes: rejectNotes.trim() });
      setSale(res.data);
      setRejecting(null);
      setRejectNotes('');
      setNotice(approve ? res.data.refund_notice ?? `Devolución de ${money(request.amount, request.currency)} aprobada y registrada.` : 'La devolución quedó rechazada. Le avisamos a quien la pidió.');
      onChanged?.();
    } catch (err) {
      setError(apiError(err, 'No se pudo revisar la devolución.'));
      load(sale.id);
    } finally {
      setBusy(false);
    }
  };

  const finishRefund = async (gone?: boolean) => {
    if (!sale) return;
    try {
      setBusy(true);
      setError('');
      setNotice('');
      const res = await api.post<VentasSchemas['SaleDetail']>(`/sales/${sale.id}/refunds/finish`, gone === undefined ? {} : { gone });
      setSale(res.data);
      setNotice(res.data.refund_notice ?? 'La devolución quedó anotada en la venta.');
      onChanged?.();
    } catch (err) {
      setError(apiError(err, 'No se pudo terminar la devolución.'));
      load(sale.id);
    } finally {
      setBusy(false);
      setGoneAnswer(null);
    }
  };

  const pendingRequest = (sale?.refund_requests ?? []).find((r) => r.status === 'pending') ?? null;
  const refunded = sale?.refunded ?? 0;
  const canCharge = can('sales.create') && Boolean(sale && !sale.deposit_outcome && (sale.status === 'pending' || sale.status === 'partial'));
  const canEdit = can('pos.view') && Boolean(sale?.can_edit);
  const canIssue = can('sales.create') && Boolean(sale && sale.status === 'paid' && !sale.invoice && !sale.free);

  const downloadPdf = async () => {
    if (!sale) return;
    try {
      setError('');
      const res = await api.get(`/sales/${sale.id}/receipt-pdf`, { responseType: 'blob' });
      downloadBlob(res.data as Blob, `Comprobante ${sale.invoice?.number ?? sale.code}.pdf`);
    } catch (err) {
      setError(apiError(err, 'No se pudo descargar el PDF.'));
    }
  };
  const codes = (sale?.appointments?.length ? sale.appointments : sale?.appointment ? [sale.appointment] : []).map((a) => a.code).filter(Boolean);
  const partialRefund = Boolean(sale && Number(amount || 0) > 0 && Number(amount || 0) < sale.refund_available - 0.001);
  const cashClosed = Boolean(sale && action === 'refund' && method === 'cash' && sale.cash_sessions.length === 0);

  return (
    <FormDrawer
      isOpen={saleId !== null}
      onClose={onClose}
      title={sale ? `Venta ${sale.code}` : 'Venta'}
      subtitle={sale ? `${momentOf(sale.created_at)} · ${sale.branch.name ?? ''}` : undefined}
      icon={<Receipt size={20} />}
    >
      {!sale ? (
        <p role={error ? 'alert' : undefined} className={`text-sm ${error ? 'text-red-600' : 'text-slate-500'}`}>{error || 'Cargando venta...'}</p>
      ) : (
        <div className="space-y-6 pb-4" data-sale={sale.status}>
          <section className="flex items-start justify-between gap-4">
            <div>
              <span className="block text-3xl font-black text-brand-ink tabular-nums">{money(sale.total, sale?.currency)}</span>
              <span className="block text-sm text-slate-600 mt-1">
                {sale.customer ? <CustomerLink id={sale.customer.id} className="font-semibold text-slate-800">{sale.customer.name}</CustomerLink> : `Sin ${vocab.client.toLowerCase()}`}
                {codes.length ? ` · ${codes.length === 1 ? 'cita' : 'citas'} ${codes.join(', ')}` : ''}
              </span>
            </div>
            <Badge data-sale-status={sale.status} tone={SALE_BADGES[sale.status]} bold className="shrink-0">{sale.status_label}</Badge>
          </section>

          {sale.status !== 'void' && (
            <ol className="flex items-center gap-1.5" data-sale-stages aria-label="Etapas del cobro">
              {SALE_STAGES.map((stage, index) => {
                const reached = sale.status === 'pending' ? index === 0 : sale.status === 'partial' ? index <= 1 : true;
                const current = (sale.status === 'pending' && stage.id === 'pending') || (sale.status === 'partial' && stage.id === 'partial') || (!['pending', 'partial'].includes(sale.status) && stage.id === 'paid');
                return (
                  <li key={stage.id} className="flex-1 min-w-0">
                    <span className={`block h-1.5 rounded-full ${reached ? 'bg-[var(--brand-link)]' : 'bg-slate-200'}`} />
                    <span className={`block mt-1 text-[11px] truncate ${current ? 'font-bold text-brand-ink' : 'text-slate-500'}`} aria-current={current ? 'step' : undefined}>{stage.label}</span>
                  </li>
                );
              })}
            </ol>
          )}

          {sale.penalty_notice && (
            <p data-penalty-notice className="text-sm text-amber-900 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
              <span className="font-bold">Por qué se cobra.</span> {sale.penalty_notice}
            </p>
          )}

          {sale.deposit_outcome === 'refund_due' && sale.status !== 'void' && (
            <p data-deposit-refund-due className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
              <span className="font-bold">Adelanto por devolver.</span> La cita se canceló a tiempo: devuélvele al cliente {money(sale.deposit ?? 0, sale?.currency)} con &quot;Devolver&quot;. Por la pasarela vuelve al mismo medio con que pagó.
            </p>
          )}
          {sale.deposit_outcome === 'retained' && (
            <p data-deposit-retained className="text-sm text-slate-600 bg-slate-50 border border-slate-200 rounded-lg px-3 py-2">
              El cliente canceló tarde o no asistió: el adelanto de {money(sale.deposit ?? 0, sale?.currency)} quedó para la empresa.
            </p>
          )}
          {(sale.deposit ?? 0) > 0 && !sale.deposit_outcome && sale.status === 'partial' && (
            <p data-deposit-paid className="text-sm text-brand-ink bg-brand-soft/15 border border-brand-soft/50 rounded-lg px-3 py-2">
              Pagó {money(sale.deposit ?? 0, sale?.currency)} de adelanto al reservar en línea. Falta {money(sale.balance, sale?.currency)}, que se cobra en la sede.
            </p>
          )}

          {sale.status === 'void' && sale.void_reason && (
            <p className="text-sm text-slate-600 bg-slate-50 border border-slate-200 rounded-lg px-3 py-2">Anulada: {sale.void_reason}</p>
          )}

          <ErrorAlert message={error} />
          <SuccessAlert message={notice} />

          {sale.refund_open && (
            <section data-refund-open={sale.refund_open.state} className="p-4 bg-amber-50 border border-amber-200 rounded-xl space-y-3">
              <p className="text-sm text-amber-900"><span className="font-bold">Devolución por terminar.</span> {sale.refund_open.message}</p>
              {sale.refund_open.state === 'uncertain' && sale.refund_open.can_finish && (
                <p className="text-sm text-amber-900">Primero pulsa «Consultar a la pasarela». Si sigue sin saberse, míralo en tu cuenta de {sale.refund_open.gateways.join(' y ')} {sale.refund_open.can_confirm ? 'y dinos si el dinero salió.' : 'o pide a la administración que lo revise: solo ella puede decir si el dinero salió.'}</p>
              )}
              {sale.refund_open.can_finish && sale.refund_open.state !== 'processing' && goneAnswer === null && (
                <div className="flex flex-wrap gap-2">
                  <button type="button" data-refund-finish disabled={busy} onClick={() => finishRefund()} className="px-4 py-2 text-sm font-bold bg-brand text-white rounded-lg hover:bg-brand-hover transition-colors disabled:opacity-50">
                    {busy ? 'Un momento...' : sale.refund_open.state === 'uncertain' ? 'Consultar a la pasarela' : 'Terminar devolución'}
                  </button>
                  {sale.refund_open.state === 'uncertain' && sale.refund_open.can_confirm && (
                    <>
                      <button type="button" data-refund-gone="yes" disabled={busy} onClick={() => setGoneAnswer(true)} className={`${ghostButton} bg-white`}>Sí salió</button>
                      <button type="button" data-refund-gone="no" disabled={busy} onClick={() => setGoneAnswer(false)} className={`${ghostButton} bg-white`}>No salió</button>
                    </>
                  )}
                </div>
              )}
              {goneAnswer !== null && (
                <div className="space-y-3 pt-3 border-t border-amber-200">
                  <p className="text-sm font-semibold text-amber-900">
                    {goneAnswer
                      ? '¿Ya viste la devolución en tu cuenta de la pasarela? Se anotará en la venta y no se puede deshacer.'
                      : '¿Revisaste que el dinero no salió? Quedará sin efecto y se podrá volver a devolver. Si en realidad salió, el cliente lo recibiría dos veces.'}
                  </p>
                  <div className="flex flex-wrap gap-2">
                    <button type="button" data-refund-gone-confirm disabled={busy} onClick={() => finishRefund(goneAnswer)} className="px-4 py-2 text-sm font-bold bg-brand text-white rounded-lg hover:bg-brand-hover transition-colors disabled:opacity-50">
                      {busy ? 'Un momento...' : goneAnswer ? 'Sí, ya salió' : 'Sí, no salió'}
                    </button>
                    <button type="button" disabled={busy} onClick={() => setGoneAnswer(null)} className={`${ghostButton} bg-white`}>Volver</button>
                  </div>
                </div>
              )}
            </section>
          )}

          {(canCharge || canIssue || canEdit || sale.can_manage || sale.can_refund) && (
            <section className="flex flex-wrap gap-2" data-actions>
              {canCharge && (
                <button type="button" data-action="charge" onClick={() => setCharging(true)} className="flex items-center gap-1.5 px-4 py-2 text-sm font-medium bg-brand text-white rounded-lg hover:bg-brand-hover shadow-sm transition-colors">
                  <Wallet size={15} /> Cobrar {money(sale.balance, sale?.currency)}
                </button>
              )}
              {canIssue && (
                <button type="button" data-action="issue-invoice" onClick={() => setCharging(true)} className={ghostButton}>
                  <Receipt size={15} /> Emitir comprobante
                </button>
              )}
              {canEdit && (
                <Link href={`/pos?venta=${sale.id}`} data-action="edit-in-pos" className={ghostButton}>
                  <ShoppingCart size={15} /> Cambiar en el punto de venta
                </Link>
              )}
              {sale.invoice && (
                <Link href={`/print/sales/${sale.id}`} target="_blank" data-action="print" className={ghostButton}>
                  <Printer size={15} /> Imprimir comprobante
                </Link>
              )}
              {sale.status !== 'void' && (sale.status !== 'pending' || sale.free) && (
                <button type="button" data-action="download-pdf" onClick={downloadPdf} className={ghostButton}>
                  <FileDown size={15} /> Descargar PDF
                </button>
              )}
              {sale.customer && sale.invoice && (sale.status === 'paid' || sale.status === 'partially_refunded') && (
                <button type="button" data-action="send-receipt" disabled={busy} onClick={sendReceipt} className={ghostButton}>
                  <Mail size={15} /> Enviar comprobante por correo
                </button>
              )}
              {sale.can_refund && !sale.refund_blocked && !pendingRequest && !sale.refund_open && (
                <button type="button" data-action="refund" onClick={() => open('refund')} className={ghostButton}>
                  <RotateCcw size={15} /> Devolver
                </button>
              )}
              {sale.can_manage && !sale.void_blocked && (
                <button type="button" data-action="void" onClick={() => open('void')} className="flex items-center gap-1.5 px-4 py-2 text-sm font-medium border border-rose-200 rounded-lg text-rose-700 hover:bg-rose-50 transition-colors">
                  <Ban size={15} /> Anular venta
                </button>
              )}
            </section>
          )}

          {action === 'void' && (
            <form onSubmit={submit} className="p-4 bg-rose-50 border border-rose-200 rounded-xl space-y-3" data-form="void">
              <p className="text-sm text-rose-800">
                La venta queda sin efecto{codes.length ? (codes.length === 1 ? ' y la cita vuelve a estar por cobrar' : ' y sus citas vuelven a estar por cobrar') : ''}{sale.coupon ? `. El cupón ${sale.coupon.code} recupera su uso` : ''}. No se borra: queda en la lista como anulada.
              </p>
              <div>
                <label className="block text-xs font-semibold uppercase tracking-wider text-rose-700 mb-1.5" htmlFor="void-reason">Motivo *</label>
                <input id="void-reason" required maxLength={255} placeholder="Ej. Se registró por error" className={inputClass} value={reason} onChange={(e) => setReason(e.target.value)} />
              </div>
              <div className="flex justify-end gap-2">
                <button type="button" onClick={() => setAction('')} className="px-3 py-2 text-sm font-medium border border-slate-200 bg-white rounded-lg text-slate-600 hover:bg-slate-50 transition-colors">No anular</button>
                <button type="submit" data-submit disabled={busy} className="px-3 py-2 text-sm font-medium bg-rose-600 text-white rounded-lg hover:bg-rose-700 transition-colors disabled:opacity-50">{busy ? 'Anulando...' : 'Anular la venta'}</button>
              </div>
            </form>
          )}

          {action === 'refund' && (
            <form onSubmit={submit} className="p-4 bg-slate-50 border border-slate-200 rounded-xl space-y-4" data-form="refund">
              <p className="text-sm text-slate-600">
                Se le devuelve dinero al cliente. Lo cobrado no se borra: queda un pago en negativo
                {sale.invoice && sale.status !== 'partial' ? ' y se emite una nota de crédito que corrige el comprobante' : ''}.
              </p>

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelClass} htmlFor="refund-amount">Monto a devolver *</label>
                  <input id="refund-amount" inputMode="decimal" required className={inputClass} value={amount} onChange={(e) => setAmount(cleanAmount(e.target.value))} />
                  <p className="text-xs text-slate-500 mt-1.5">Hasta {money(sale.refund_available, sale?.currency)}. Puede ser una parte.</p>
                  {(sale.refund_to_loyalty ?? 0) > 0 && (
                    <p data-refund-loyalty className="text-xs text-slate-500 mt-1">{money(sale.refund_to_loyalty ?? 0, sale?.currency)} se pagaron con gift card o puntos: esa parte vuelve a la gift card o a los puntos, en proporción a lo que devuelvas. El resto sale por el medio que elijas.</p>
                  )}
                  {(sale.refund_approval_over ?? 0) > 0 && Number(amount || 0) > (sale.refund_approval_over ?? 0) && (
                    <p data-needs-approval className="text-xs text-amber-700 mt-1">Pasa de {money(sale.refund_approval_over ?? 0, sale?.currency)}: quedará pedida hasta que otra persona la apruebe.</p>
                  )}
                </div>
                <div>
                  <label className={labelClass} htmlFor="refund-reason">Motivo *</label>
                  <input id="refund-reason" required maxLength={255} placeholder="Ej. No se realizó el servicio" className={inputClass} value={reason} onChange={(e) => setReason(e.target.value)} />
                </div>
              </div>

              <div>
                <span className={labelClass}>¿Cómo se devuelve el dinero?</span>
                <div className="flex flex-wrap gap-2" role="radiogroup" aria-label="Medio de la devolución">
                  {sale.refund_methods.map((option) => (
                    <button key={option.value} type="button" role="radio" aria-checked={method === option.value} data-refund-method={option.value} onClick={() => { setMethod(option.value); setError(''); }} className={chip(method === option.value)}>
                      {METHOD_ICONS[option.value]} {option.label}
                    </button>
                  ))}
                </div>
                {sale.refund_suggested && method !== sale.refund_suggested && (
                  <p className="text-xs text-amber-700 mt-1.5" data-refund-suggested>Se pagó con {sale.refund_methods.find((m) => m.value === sale.refund_suggested)?.label.toLowerCase() ?? 'otro medio'}: lo usual es devolver por el mismo medio.</p>
                )}
                <p className="text-xs text-slate-500 mt-1.5">
                  {method === 'cash' ? 'El efectivo sale de la caja abierta de la sede y queda como movimiento del turno.' : method === 'gateway' ? 'La pasarela devuelve el dinero al mismo medio con que pagó el cliente. Si pagó en varias partes, cada parte vuelve por donde entró.' : 'Haz la devolución por ese medio fuera del sistema; aquí queda registrada.'}
                </p>
              </div>

              {(sale.refund_stock ?? []).length > 0 && (
                <div data-refund-stock>
                  <span className={labelClass}>Productos que vuelven al stock</span>
                  {partialRefund ? (
                    <div className="space-y-2">
                      {(sale.refund_stock ?? []).map((item) => (
                        <div key={item.product_id} className="flex items-center justify-between gap-3">
                          <label htmlFor={`restock-${item.product_id}`} className="flex-1 text-sm text-slate-700 min-w-0">{item.name} <span className="text-xs text-slate-500">(hasta {item.left})</span></label>
                          <div className="w-24 shrink-0">
                            <input id={`restock-${item.product_id}`} data-restock={item.product_id} inputMode="decimal" placeholder="0" className={`${inputClass} text-right`} value={restock[item.product_id] ?? ''} onChange={(e) => setRestock((prev) => ({ ...prev, [item.product_id]: cleanAmount(e.target.value) }))} />
                          </div>
                        </div>
                      ))}
                      <p className="text-xs text-slate-500">Escribe cuántas unidades te devolvió el cliente. Si no devolvió ninguna, déjalo vacío.</p>
                    </div>
                  ) : (
                    <p className="text-xs text-slate-500">Al devolver todo, vuelven al stock solos: {(sale.refund_stock ?? []).map((item) => `${item.left} de ${item.name}`).join(', ')}.</p>
                  )}
                </div>
              )}

              {cashClosed && (
                <p data-cash-closed className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                  La caja de esta sede está cerrada. <Link href="/cash" className="font-semibold underline underline-offset-2 hover:text-brand-ink">Abrir caja</Link> o devuelve por otro medio.
                </p>
              )}

              {method === 'cash' && sale.cash_sessions.length > 1 && (
                <Select label="Caja" placeholder="La caja que tienes abierta" value={sessionId} onChange={(e) => setSessionId(String(e.target.value))} options={sale.cash_sessions.map((s) => ({ value: s.id, label: cashLabel(s) }))} />
              )}
              {method === 'cash' && sale.cash_sessions.length === 1 && <p data-cash-target className="text-xs text-slate-500">Sale de {cashLabel(sale.cash_sessions[0])}.</p>}

              <div className="flex justify-end gap-2">
                <button type="button" onClick={() => setAction('')} className="px-3 py-2 text-sm font-medium border border-slate-200 bg-white rounded-lg text-slate-600 hover:bg-slate-50 transition-colors">Cancelar</button>
                <button type="submit" data-submit disabled={busy || Number(amount || 0) <= 0} className="px-4 py-2 text-sm font-bold bg-brand text-white rounded-lg hover:bg-brand-hover transition-colors disabled:opacity-50">
                  {busy ? 'Registrando...' : `Devolver ${money(Number(amount || 0), sale?.currency)}`}
                </button>
              </div>
            </form>
          )}

          {(sale.refund_requests ?? []).length > 0 && (
            <section className="rounded-2xl border border-slate-200 overflow-hidden" data-refund-requests>
              <div className="px-5 py-3 bg-slate-50/80 border-b border-slate-100">
                <span className="text-[11px] font-bold text-slate-500 uppercase tracking-wider">Devoluciones pedidas</span>
              </div>
              <ul className="divide-y divide-slate-100">
                {(sale.refund_requests ?? []).map((request) => (
                  <li key={request.id} className="px-5 py-3 space-y-1.5" data-refund-request={request.status}>
                    <div className="flex items-start justify-between gap-3">
                      <span className="text-sm font-semibold text-slate-800">{request.reason}</span>
                      <span className="text-sm font-bold text-slate-800 tabular-nums shrink-0">{money(request.amount, request.currency)}</span>
                    </div>
                    <span className="block text-xs text-slate-500">
                      {request.method_label} · pidió {request.requested_by ?? '—'} · {momentOf(request.requested_at)}
                    </span>
                    <span className={`block text-xs font-semibold ${request.status === 'pending' ? 'text-amber-700' : request.status === 'approved' ? 'text-emerald-700' : 'text-rose-700'}`}>
                      {request.status_label}{request.reviewed_by ? ` por ${request.reviewed_by}` : ''}{request.review_notes ? `: ${request.review_notes}` : ''}
                    </span>
                    {request.status === 'pending' && !request.can_review && (
                      <span className="block text-xs text-slate-500">{request.mine ? 'La aprueba otra persona con el permiso "Aprobar devoluciones".' : 'Espera a que la apruebe alguien con permiso.'}</span>
                    )}
                    {request.can_review && !sale.refund_open && rejecting !== request.id && (
                      <div className="flex flex-wrap justify-end gap-2 pt-1">
                        <button type="button" data-request-action="reject" disabled={busy} onClick={() => { setRejecting(request.id); setRejectNotes(''); setError(''); }} className="px-3 py-2 text-sm font-medium border border-slate-200 bg-white rounded-lg text-slate-600 hover:bg-slate-50 transition-colors">Rechazar</button>
                        <button type="button" data-request-action="approve" disabled={busy} onClick={() => reviewRequest(request, true)} className="px-4 py-2 text-sm font-bold bg-brand text-white rounded-lg hover:bg-brand-hover transition-colors disabled:opacity-50">Aprobar y devolver</button>
                      </div>
                    )}
                    {request.can_review && rejecting === request.id && (
                      <div className="space-y-2 pt-1">
                        <label className={labelClass} htmlFor="reject-notes">¿Por qué no se aprueba? *</label>
                        <input id="reject-notes" maxLength={255} className={inputClass} value={rejectNotes} onChange={(e) => setRejectNotes(e.target.value)} />
                        <div className="flex justify-end gap-2">
                          <button type="button" onClick={() => setRejecting(null)} className="px-3 py-2 text-sm font-medium border border-slate-200 bg-white rounded-lg text-slate-600 hover:bg-slate-50 transition-colors">Volver</button>
                          <button type="button" data-request-action="confirm-reject" disabled={busy} onClick={() => reviewRequest(request, false)} className="px-3 py-2 text-sm font-medium bg-rose-600 text-white rounded-lg hover:bg-rose-700 transition-colors disabled:opacity-50">Rechazar la devolución</button>
                        </div>
                      </div>
                    )}
                  </li>
                ))}
              </ul>
            </section>
          )}

          {sale.can_refund && sale.refund_blocked && sale.status !== 'void' && sale.status !== 'refunded' && sale.paid > 0 && (
            <p data-refund-blocked className="text-xs text-slate-500">{sale.refund_blocked}</p>
          )}

          <section className="rounded-2xl border border-slate-200 overflow-hidden">
            <div className={cardHead}><span className={sectionTitle}>Detalle</span></div>
            <div className="px-5 py-4 space-y-2 text-sm">
              {sale.items.map((item) => (
                <div key={item.id} className="flex items-start justify-between gap-3">
                  <span className="font-semibold text-slate-800">{item.quantity > 1 ? `${item.quantity} × ` : ''}{item.description}</span>
                  <span className="font-semibold text-slate-800 tabular-nums">{money(item.total, sale?.currency)}</span>
                </div>
              ))}
              {sale.coupon && (
                <div className="flex items-start justify-between gap-3 text-emerald-700">
                  <span className="flex items-center gap-1.5 font-medium"><TicketPercent size={15} /> Cupón {sale.coupon.code} ({sale.coupon.benefit})</span>
                  <span className="font-semibold tabular-nums">− {money(sale.coupon.discount, sale?.currency)}</span>
                </div>
              )}
              {(sale.manual_discount ?? 0) > 0 && (
                <div className="flex items-start justify-between gap-3 text-emerald-700" data-sale-manual-discount>
                  <span className="font-medium">Descuento a mano{sale.discount_reason ? ` (${sale.discount_reason})` : ''}</span>
                  <span className="font-semibold tabular-nums">− {money(sale.manual_discount ?? 0, sale?.currency)}</span>
                </div>
              )}
              <div className="pt-2 mt-2 border-t border-dashed border-slate-200 space-y-1 text-slate-500">
                <TaxRows total={sale.total} tip={sale.tip ?? 0} tax={sale.tax} taxRate={sale.tax_rate} included={sale.prices_include_tax} detail={sale.tax_detail} currency={sale?.currency} />
                {(sale.tip ?? 0) > 0 && <div className="flex justify-between" data-sale-tip><span>Propina{sale.tip_professional?.name ? ` · para ${sale.tip_professional.name}` : ''}</span><span className="tabular-nums">{money(sale.tip ?? 0, sale?.currency)}</span></div>}
              </div>
              <div className="flex items-center justify-between pt-2 border-t border-slate-200">
                <span className="font-bold text-brand-ink">Total</span>
                <span className="text-lg font-black text-brand-ink tabular-nums">{money(sale.total, sale?.currency)}</span>
              </div>
              {sale.balance > 0 && sale.status !== 'void' && (
                <div className="flex justify-between text-amber-700 font-semibold" data-balance><span>Por cobrar</span><span className="tabular-nums">{money(sale.balance, sale?.currency)}</span></div>
              )}
              {refunded > 0 && (
                <div className="flex justify-between text-rose-700 font-semibold" data-refunded><span>Devuelto</span><span className="tabular-nums">− {money(refunded, sale?.currency)}</span></div>
              )}
            </div>
          </section>

          <section className="rounded-2xl border border-slate-200 overflow-hidden flex flex-col" data-payments>
            <div className={cardHead}><span className={sectionTitle}>Pagos y devoluciones de dinero</span></div>
            <PagedList<SalePayment>
              items={sale.payments}
              empty="Aún no se ha cobrado nada."
              renderRow={(payment) => (
                <li key={payment.id} className="flex items-center gap-3 px-5 py-3">
                  <span className={`p-2 rounded-lg shrink-0 ${payment.amount < 0 ? 'bg-rose-50 text-rose-600' : 'bg-brand-soft/20 text-brand-ink'}`}>{payment.amount < 0 ? <RotateCcw size={16} /> : METHOD_ICONS[payment.method] ?? <Wallet size={16} />}</span>
                  <span className="flex-1 min-w-0">
                    <span className="block text-sm font-semibold text-slate-800">{payment.amount < 0 ? `Devolución · ${payment.method_label}` : `${payment.method_label}${payment.reference ? ` · ${payment.reference}` : ''}`}</span>
                    <span className="block text-xs text-slate-500 truncate">{momentOf(payment.at)}{payment.by ? ` · ${payment.by}` : ''}{payment.register ? ` · ${payment.register}` : ''}</span>
                  </span>
                  <span className={`text-sm font-bold tabular-nums ${payment.amount < 0 ? 'text-rose-700' : 'text-slate-800'}`}>{payment.amount < 0 ? `− ${money(Math.abs(payment.amount), sale?.currency)}` : money(payment.amount, sale?.currency)}</span>
                </li>
              )}
            />
          </section>

          {sale.commissions && sale.commissions.length > 0 && (
            <section className="rounded-2xl border border-slate-200 overflow-hidden" data-sale-commissions>
              <div className={cardHead}><span className={sectionTitle}>Comisiones de esta venta</span></div>
              <ul className="divide-y divide-slate-100">
                {sale.commissions.map((c) => (
                  <li key={c.id} className="flex items-start justify-between gap-3 px-5 py-3">
                    <span className="min-w-0">
                      <span className="block text-sm font-semibold text-slate-800">{c.professional ?? vocab.pro}</span>
                      <span className="block text-xs text-slate-500">{c.description} · {c.percent > 0 ? `${c.percent} % de ${money(c.base, sale?.currency)}` : ''}{c.fixed > 0 ? `${c.percent > 0 ? ' + ' : ''}${money(c.fixed, sale?.currency)} fijo` : ''} · {c.status_label}{c.source_label !== 'Venta' ? ` · ${c.source_label}` : ''}</span>
                    </span>
                    <span className={`text-sm font-bold tabular-nums ${c.amount < 0 ? 'text-rose-700' : 'text-slate-800'}`}>{money(c.amount, sale?.currency)}</span>
                  </li>
                ))}
              </ul>
            </section>
          )}

          {sale.invoice && (
            <section className="rounded-2xl border border-slate-200 overflow-hidden" data-invoice={sale.invoice.number}>
              <div className="flex items-center justify-between gap-3 px-5 py-3 bg-brand text-white">
                <span className="flex items-center gap-2 text-sm font-bold"><Receipt size={16} className="text-brand-soft" /> {sale.invoice.doc_type_label}</span>
                <span className="text-sm font-black tabular-nums">{sale.invoice.number}</span>
              </div>
              <div className="px-5 py-3 text-sm text-slate-600">
                <span className="block">A nombre de <span className="font-semibold text-slate-800">{sale.invoice.customer_name ?? 'Cliente varios'}</span>{sale.invoice.customer_doc_number ? ` · ${sale.invoice.customer_doc_number}` : ''}</span>
                <span className="block text-xs text-slate-500 mt-0.5">
                  {momentOf(sale.invoice.issued_at)} · {sale.invoice.simulated ? 'Comprobante de prueba (simulado): no se envió a SUNAT' : SUNAT_LABELS[sale.invoice.sunat_status]}
                </span>
              </div>
            </section>
          )}

          {sale.refunds.length > 0 && (
            <section className="rounded-2xl border border-slate-200 overflow-hidden flex flex-col" data-refunds>
              <div className={cardHead}><span className={sectionTitle}>Devoluciones</span></div>
              <PagedList<SaleRefund>
                items={sale.refunds}
                empty="Sin devoluciones."
                renderRow={(refund) => (
                  <li key={refund.id} className="px-5 py-3">
                    <div className="flex items-start justify-between gap-3">
                      <span className="text-sm font-semibold text-slate-800">{refund.reason}</span>
                      <span className="text-sm font-bold text-rose-700 tabular-nums shrink-0">− {money(refund.amount, sale?.currency)}</span>
                    </div>
                    <span className="block text-xs text-slate-500">
                      {refund.method_label} · {momentOf(refund.at)}{refund.by ? ` · ${refund.by}` : ''}
                    </span>
                    {refund.credit_note && (
                      <span className="block text-xs font-medium text-brand-accent mt-0.5" data-credit-note={refund.credit_note.number}>
                        Nota de crédito {refund.credit_note.number}{refund.credit_note.simulated ? ' · simulación' : ''}
                        {' · '}<Link href={`/print/sales/${sale.id}?nota=${refund.credit_note.id}`} target="_blank" data-print-credit-note className="underline underline-offset-2 hover:text-brand-ink">Imprimir</Link>
                      </span>
                    )}
                  </li>
                )}
              />
            </section>
          )}
        </div>
      )}

      <ChargePanel
        appointmentId={null}
        saleId={charging && sale ? sale.id : null}
        onClose={() => { setCharging(false); if (saleId) load(saleId); }}
        onChanged={() => onChanged?.()}
      />
    </FormDrawer>
  );
}
