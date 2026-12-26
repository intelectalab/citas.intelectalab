'use client';

import NextVisitCard from './NextVisitCard';
import Button from '@/app/components/common/Button';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { useEffect, useRef, useState } from 'react';
import Link from 'next/link';
import { Copy, Gift, Mail, ExternalLink, Link2, RefreshCw, Sparkles, Wallet, X } from 'lucide-react';
import { api } from '@/lib/axios';
import type { VentasSchemas } from '@/types/panel';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Select from '@/app/components/common/Select';
import { apiError } from '@/features/appointments/appointments';
import { cleanAmount, money, momentOf, type ChargeContext } from '../sales';
import { outcomeOf } from '@/features/messages/messages';
import { useVocabulary } from '@/hooks/useVocabulary';
import { chip, METHOD_ICONS, newKey } from './chargeParts';
import { ChargeSummary, DocFields, InvoiceCard, PackageNotes, PaymentsList } from './ChargeSections';
import { cashLabel } from '@/features/sales/cashLabel';

interface ChargePanelProps {
  appointmentId: string | null;
  saleId?: string | null;
  initialAmount?: number;
  appointmentCode?: string;
  onClose: () => void;
  onChanged?: (context: ChargeContext) => void;
}


export default function ChargePanel({ appointmentId, saleId = null, initialAmount, appointmentCode, onClose, onChanged }: ChargePanelProps) {
  const vocab = useVocabulary();
  const base = appointmentId ? `/appointments/${appointmentId}` : saleId ? `/sales/${saleId}` : null;
  const contextUrl = appointmentId ? `${base}/sale` : `${base}/charge`;
  const payUrl = appointmentId ? `${base}/charge` : `${base}/pay`;
  const [context, setContext] = useState<ChargeContext | null>(null);
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const [method, setMethod] = useState('cash');
  const [amount, setAmount] = useState('');
  const [received, setReceived] = useState('');
  const [reference, setReference] = useState('');
  const [referenceMissing, setReferenceMissing] = useState(false);
  const [sessionId, setSessionId] = useState('');
  const [docType, setDocType] = useState('');
  const [ruc, setRuc] = useState('');
  const [businessName, setBusinessName] = useState('');
  const [address, setAddress] = useState('');
  const [couponInput, setCouponInput] = useState('');
  const [couponCode, setCouponCode] = useState('');
  const [couponError, setCouponError] = useState('');
  const [checkingCoupon, setCheckingCoupon] = useState(false);
  const attempt = useRef(newKey());
  const [copied, setCopied] = useState(false);

  const balanceOf = (data: ChargeContext) => (data.sale ? data.sale.balance : data.preview.total);

  const apply = (data: ChargeContext) => {
    setContext(data);
    setAmount((initialAmount && initialAmount > 0 ? Math.min(initialAmount, balanceOf(data)) : balanceOf(data)).toFixed(2));
    setReceived('');
    setReference('');
    setSessionId((current) => (data.cash.sessions.some((s) => s.id === current) ? current : ''));
    setDocType((current) => current || data.default_doc_type);
    attempt.current = newKey();
  };

  useEffect(() => {
    if (!base) return;

    setContext(null);
    setError('');
    setNotice('');
    setMethod('cash');
    setDocType('');
    setRuc('');
    setBusinessName('');
    setAddress('');
    setCouponInput('');
    setCouponCode('');
    setCouponError('');
    setLoading(true);

    api.get<VentasSchemas['ChargeContext']>(contextUrl)
      .then((res) => apply(res.data))
      .catch((err) => setError(apiError(err, appointmentId ? 'No se pudo cargar el cobro de la cita.' : 'No se pudo cargar el cobro de la venta.')))
      .finally(() => setLoading(false));
  }, [base, contextUrl, appointmentId]);

  const sale = context?.sale ?? null;
  const totals = sale ?? context?.preview;
  const balance = context ? balanceOf(context) : 0;
  const paidSale = sale?.status === 'paid' ? sale : null;
  const isPaid = paidSale !== null;
  const [unpaidSeen, setUnpaidSeen] = useState(false);
  const justPaid = Boolean(paidSale && (unpaidSeen || paidSale.free));

  useEffect(() => { setUnpaidSeen(false); }, [base]);
  useEffect(() => { if (context && context.sale?.status !== 'paid') setUnpaidSeen(true); }, [context]);
  const invoice = sale?.invoice ?? null;
  const canPay = !sale || sale.status === 'pending' || sale.status === 'partial';
  const isCash = method === 'cash';
  const isGiftCard = method === 'gift_card';
  const isPoints = method === 'points';
  const isCredit = method === 'credit';
  const creditBalance = context?.credit?.balance ?? 0;
  const loyalty = context?.loyalty ?? null;
  const pointsInfo = loyalty?.points ?? null;
  const needsReference = isGiftCard || (context?.methods.find((m) => m.value === method)?.needs_reference ?? false);
  const allowPartial = Boolean(context?.partial_payments || isGiftCard || isPoints || isCredit);
  const cashClosed = Boolean(context && isCash && context.cash.required && context.cash.sessions.length === 0);

  useEffect(() => {
    if (context && isCredit && creditBalance <= 0) setMethod('cash');
  }, [context, isCredit, creditBalance]);
  const amountNumber = Number(amount || 0);
  const pointsNeeded = isPoints && pointsInfo && pointsInfo.point_value > 0 ? Math.ceil(amountNumber / pointsInfo.point_value) : 0;
  const change = isCash && received ? Math.max(0, Number(received) - amountNumber) : 0;
  const completes = amountNumber >= balance - 0.001;
  const appliedCoupon = sale ? sale.coupon : context?.coupon ?? null;
  const links = context?.links;
  const currentLink = links?.current ?? null;
  const pendingLink = currentLink?.status === 'pending' ? currentLink : null;
  const isLink = method === 'link';
  const qr = method === 'yape' || method === 'plin' ? context?.qr?.[method] ?? null : null;

  useEffect(() => {
    if (!base || !pendingLink) return;

    const timer = setInterval(() => {
      api.get<VentasSchemas['ChargeContext']>(contextUrl).then((res) => {
        const data: ChargeContext = res.data;
        setContext(data);
        if (data.sale?.status !== context?.sale?.status) onChanged?.(data);
        if (data.sale?.status === 'paid') setNotice(`Pago recibido por link: la venta ${data.sale.code} quedó pagada.`);
      }).catch(() => undefined);
    }, 10000);

    return () => clearInterval(timer);
  }, [base, contextUrl, pendingLink, context?.sale?.status, onChanged]);

  const createLink = async (deposit = false) => {
    if (!base) return;

    try {
      setSaving(true);
      setError('');
      setNotice('');
      if (appointmentId) {
        await api.post(`/appointments/${appointmentId}/link`, { coupon_code: !sale && couponCode ? couponCode : null, ...(deposit ? { deposit: true } : {}) });
      } else {
        await api.post(`/sales/${saleId}/links`);
      }
      const res = await api.get<VentasSchemas['ChargeContext']>(contextUrl);
      apply(res.data);
      setMethod('link');
      onChanged?.(res.data);
    } catch (err) {
      setError(apiError(err, 'No se pudo crear el link de pago.'));
    } finally {
      setSaving(false);
    }
  };

  const cancelLink = async () => {
    if (!pendingLink) return;

    try {
      setSaving(true);
      setError('');
      await api.post(`/payment-links/${pendingLink.id}/cancel`);
      const res = await api.get<VentasSchemas['ChargeContext']>(contextUrl);
      apply(res.data);
      setMethod('link');
    } catch (err) {
      setError(apiError(err, 'No se pudo anular el link.'));
    } finally {
      setSaving(false);
    }
  };

  const refreshLink = async () => {
    try {
      const res = await api.get<VentasSchemas['ChargeContext']>(contextUrl);
      setContext(res.data);
      if (res.data.sale?.status === 'paid') {
        setNotice(`Pago recibido por link: la venta ${res.data.sale.code} quedó pagada.`);
        onChanged?.(res.data);
      } else {
        setNotice('Todavía no llega el pago.');
      }
    } catch (err) {
      setError(apiError(err, 'No se pudo revisar el pago.'));
    }
  };

  const emailLink = async () => {
    if (!pendingLink) return;
    try {
      setSaving(true);
      setError('');
      setNotice('');
      const res = await api.post(`/payment-links/${pendingLink.id}/send`);
      const outcome = outcomeOf(res.data, 'el link de pago');
      if (outcome.ok) setNotice(outcome.text); else setError(outcome.text);
    } catch (err) {
      setError(apiError(err, 'No se pudo enviar el link por correo.'));
    } finally {
      setSaving(false);
    }
  };

  const copyLink = async () => {
    if (!pendingLink) return;
    try {
      await navigator.clipboard.writeText(pendingLink.url);
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    } catch {
      setError('No se pudo copiar: selecciona el link y cópialo a mano.');
    }
  };

  const applyCoupon = async (code: string) => {
    if (!appointmentId) return;

    try {
      setCheckingCoupon(true);
      setCouponError('');
      const res = await api.get(`/appointments/${appointmentId}/sale`, { params: code ? { coupon: code } : {} });
      apply(res.data);
      setCouponCode(code);
      setCouponInput('');
    } catch (err) {
      setCouponError(apiError(err, 'No se pudo revisar el cupón.'));
    } finally {
      setCheckingCoupon(false);
    }
  };

  const applyPackage = async (packageId: string | null) => {
    if (!appointmentId) return;

    try {
      setSaving(true);
      setError('');
      setNotice('');
      const res = packageId
        ? await api.post(`/appointments/${appointmentId}/package`, { customer_package_id: packageId })
        : await api.delete(`/appointments/${appointmentId}/package`);
      apply(res.data);
      setNotice(packageId ? `Listo: esta cita se paga con el paquete ${res.data.package?.current?.code ?? ''}.` : 'La cita ya no usa el paquete: se cobra aparte.');
      onChanged?.(res.data);
    } catch (err) {
      setError(apiError(err, packageId ? 'No se pudo usar el paquete.' : 'No se pudo quitar el paquete.'));
    } finally {
      setSaving(false);
    }
  };

  const docPayload = () => ({
    doc_type: docType,
    ...(docType === 'factura' ? { ruc: ruc.trim(), business_name: businessName.trim(), address: address.trim() || null } : {}),
  });

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!base || !context) return;
    if (!isLink && !(amountNumber > 0)) {
      setError('Escribe el monto a cobrar.');
      return;
    }
    if (!isLink && needsReference && !reference.trim()) {
      setReferenceMissing(true);
      setError(isGiftCard ? 'Escribe el código de la gift card.' : 'Escribe el n.º de operación del pago.');
      return;
    }

    try {
      setSaving(true);
      setError('');
      setNotice('');
      const res = await api.post(payUrl, {
        method,
        amount: amountNumber,
        received: isCash && received ? Number(received) : null,
        reference: needsReference ? reference.trim() : null,
        cash_session_id: isCash && sessionId ? sessionId : null,
        idempotency_key: attempt.current,
        coupon_code: !sale && couponCode ? couponCode : null,
        ...docPayload(),
      });
      const data: ChargeContext = res.data;
      apply(data);
      setNotice(
        data.sale?.status === 'paid'
          ? `Cobro registrado: la venta ${data.sale.code} quedó pagada.${data.change ? ` Vuelto: ${money(data.change, context?.sale?.currency ?? context?.preview.currency)}.` : ''}`
          : `Pago registrado. Saldo por cobrar: ${money(data.sale?.balance, context?.sale?.currency ?? context?.preview.currency)}.${data.change ? ` Vuelto: ${money(data.change, context?.sale?.currency ?? context?.preview.currency)}.` : ''}`,
      );
      onChanged?.(data);
    } catch (err) {
      setError(apiError(err, 'No se pudo registrar el pago.'));
    } finally {
      setSaving(false);
    }
  };

  const issueInvoice = async () => {
    if (!base) return;

    try {
      setSaving(true);
      setError('');
      const res = await api.post(`${base}/invoice`, docPayload());
      apply(res.data);
      onChanged?.(res.data);
    } catch (err) {
      setError(apiError(err, 'No se pudo emitir el comprobante.'));
    } finally {
      setSaving(false);
    }
  };

  const docFields = context && <DocFields context={context} docType={docType} setDocType={setDocType} ruc={ruc} setRuc={setRuc} businessName={businessName} setBusinessName={setBusinessName} address={address} setAddress={setAddress} />;

  return (
    <FormDrawer
      isOpen={base !== null}
      onClose={onClose}
      title={sale ? `Cobro ${sale.code}` : `Cobrar cita${appointmentCode ? ` ${appointmentCode}` : ''}`}
      subtitle={context ? [context.customer?.name, context.item].filter(Boolean).join(' · ') : undefined}
      icon={<Wallet size={20} />}
    >
      {loading || !context || !totals ? (
        <p role={error ? 'alert' : undefined} className={`text-sm ${error ? 'text-red-600' : 'text-slate-500'}`}>{error || 'Cargando cobro...'}</p>
      ) : (
        <div className="space-y-6 pb-4" data-charge>
          <ChargeSummary context={context} sale={sale} totals={totals} appliedCoupon={appliedCoupon} isPaid={isPaid} pointsInfo={pointsInfo} />

          <PackageNotes appointmentId={appointmentId} context={context} sale={sale} canPay={canPay} saving={saving} applyPackage={applyPackage} />

          <ErrorAlert message={error} />
          <SuccessAlert message={notice} />

          {sale && !canPay && !isPaid && (
            <p data-closed className="text-sm text-slate-600 bg-slate-50 border border-slate-200 rounded-lg px-3 py-2">
              Esta venta está {sale.status_label.toLowerCase()}{(sale.refunded ?? 0) > 0 ? `: se devolvieron ${money(sale.refunded, context?.sale?.currency ?? context?.preview.currency)}` : ''}. El detalle está en Ventas.
            </p>
          )}

          {context.blocked && !sale && <p data-blocked className="text-sm text-slate-600 bg-slate-50 border border-slate-200 rounded-lg px-3 py-2">{context.blocked}</p>}

          {canPay && !context.blocked && (
            <form onSubmit={handleSubmit} noValidate className="space-y-5" data-pay-form>
              <div>
                <span className={labelClass}>Medio de pago</span>
                <div className="flex flex-wrap gap-2" role="radiogroup" aria-label="Medio de pago">
                  {context.methods.map((option) => (
                    <button key={option.value} type="button" role="radio" aria-checked={method === option.value} data-method={option.value} onClick={() => { setMethod(option.value); setAmount((initialAmount && initialAmount > 0 ? Math.min(initialAmount, balance) : balance).toFixed(2)); setError(''); }} className={chip(method === option.value)}>
                      {METHOD_ICONS[option.value]} {option.label}
                    </button>
                  ))}
                  {loyalty?.gift_cards_enabled && (
                    <button
                      type="button"
                      role="radio"
                      aria-checked={isGiftCard}
                      data-method="gift_card"
                      onClick={() => {
                        setMethod('gift_card');
                        setError('');
                        const firstCard = loyalty.customer_gift_cards[0];
                        if (firstCard) {
                          setReference(firstCard.code);
                          setAmount(Math.min(balance, firstCard.balance).toFixed(2));
                        } else {
                          setReference('');
                          setAmount(balance.toFixed(2));
                        }
                      }}
                      className={chip(isGiftCard)}
                    >
                      <Gift size={16} /> Gift card
                    </button>
                  )}
                  {loyalty?.points_enabled && pointsInfo?.can_redeem && (
                    <button
                      type="button"
                      role="radio"
                      aria-checked={isPoints}
                      data-method="points"
                      onClick={() => {
                        setMethod('points');
                        setError('');
                        setAmount(Math.min(balance, pointsInfo.max_amount).toFixed(2));
                      }}
                      className={chip(isPoints)}
                    >
                      <Sparkles size={16} /> Puntos ({pointsInfo.balance} pts)
                    </button>
                  )}
                  {creditBalance > 0 && (
                    <button
                      type="button"
                      role="radio"
                      aria-checked={isCredit}
                      data-method="credit"
                      onClick={() => {
                        setMethod('credit');
                        setError('');
                        setReference('');
                        setAmount(Math.min(balance, creditBalance).toFixed(2));
                      }}
                      className={chip(isCredit)}
                    >
                      <Wallet size={16} /> Saldo a favor ({money(creditBalance, context?.sale?.currency ?? context?.preview.currency)})
                    </button>
                  )}
                  {links?.ready && (
                    <button type="button" role="radio" aria-checked={isLink} data-method="link" onClick={() => { setMethod('link'); setError(''); }} className={chip(isLink)}>
                      <Link2 size={16} /> Link de pago
                    </button>
                  )}
                </div>
              </div>

              {pendingLink && !isLink && (
                <p data-link-pending-note className="text-sm text-brand-ink bg-brand-soft/15 border border-brand-soft/50 rounded-lg px-3 py-2">
                  Hay un link de pago esperando: si cobras aquí, ese link se anula para que no se pague dos veces.
                </p>
              )}

              {isLink && (
                <div className="space-y-3" data-link-box>
                  {pendingLink ? (
                    <div className="rounded-xl border border-brand-soft bg-brand-soft/10 p-4 space-y-3">
                      <div className="flex items-center justify-between gap-3">
                        <span className="text-sm font-bold text-brand-ink">{pendingLink.status_label} · {money(pendingLink.amount, pendingLink.currency)}</span>
                        <span className="text-xs text-slate-500">Vence {momentOf(pendingLink.expires_at)}</span>
                      </div>
                      <input readOnly aria-label="Link de pago" data-link-url value={pendingLink.url} onFocus={(e) => e.target.select()} className={`${inputClass} font-mono text-xs`} />
                      <div className="flex flex-wrap gap-2">
                        <button type="button" data-link-copy onClick={copyLink} className="flex items-center gap-1.5 px-3 py-2 text-sm font-semibold bg-brand text-white rounded-lg hover:bg-brand-hover transition-colors">
                          <Copy size={14} /> {copied ? '¡Copiado!' : 'Copiar'}
                        </button>
                        <Link href={new URL(pendingLink.url).pathname} target="_blank" rel="noreferrer" data-link-open className="flex items-center gap-1.5 px-3 py-2 text-sm font-semibold border border-slate-200 bg-white rounded-lg text-slate-700 hover:bg-slate-50 transition-colors">
                          <ExternalLink size={14} /> Abrir
                        </Link>
                        <button type="button" data-link-email disabled={saving} onClick={emailLink} className="flex items-center gap-1.5 px-3 py-2 text-sm font-semibold border border-slate-200 bg-white rounded-lg text-slate-700 hover:bg-slate-50 transition-colors disabled:opacity-50">
                          <Mail size={14} /> Enviar por correo
                        </button>
                        <button type="button" data-link-refresh onClick={refreshLink} className="flex items-center gap-1.5 px-3 py-2 text-sm font-semibold border border-slate-200 bg-white rounded-lg text-slate-700 hover:bg-slate-50 transition-colors">
                          <RefreshCw size={14} /> ¿Ya pagó?
                        </button>
                        <button type="button" data-link-cancel disabled={saving} onClick={cancelLink} className="ml-auto px-3 py-2 text-sm font-semibold text-rose-700 hover:bg-rose-50 rounded-lg transition-colors">
                          Anular link
                        </button>
                      </div>
                      <p className="text-xs text-slate-500">
                        Envíalo por correo con el botón, o cópialo y mándalo por WhatsApp. Cuando pague, la venta pasa a pagada sola y se emite el comprobante.
                        {pendingLink.simulated ? ' Es un link de prueba: al abrirlo verás botones para simular el pago.' : ''}
                      </p>
                    </div>
                  ) : (
                    <div className="rounded-xl border border-slate-200 p-4 space-y-3">
                      {currentLink && (
                        <p className="text-xs text-slate-500" data-link-previous>
                          El link anterior quedó {currentLink.status_label.toLowerCase()}{currentLink.cancel_reason ? `: ${currentLink.cancel_reason}` : '.'}
                        </p>
                      )}
                      <p className="text-sm text-slate-600">
                        Se crea un link para pagar {money(balance, context?.sale?.currency ?? context?.preview.currency)} en línea, con tarjeta u otro medio que acepte la pasarela. Vence en {links?.hours ?? 24} horas.
                      </p>
                      {links?.simulated && <p className="text-xs text-amber-700">Tu empresa usa la pasarela simulada: el link sirve para probar, no cobra dinero.</p>}
                      <div className="flex flex-wrap gap-2">
                        <button type="button" data-link-create disabled={saving} onClick={() => createLink()} className="flex items-center gap-1.5 px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover shadow-sm transition-colors disabled:opacity-50">
                          <Link2 size={15} /> {saving ? 'Creando...' : 'Crear link de pago'}
                        </button>
                        {appointmentId && context?.deposit_link ? (
                          <button type="button" data-link-deposit disabled={saving} onClick={() => createLink(true)} className="flex items-center gap-1.5 px-4 py-2.5 text-sm font-bold border border-slate-200 bg-white text-brand-ink rounded-xl hover:bg-slate-50 transition-colors disabled:opacity-50">
                            <Link2 size={15} /> Solo el adelanto ({money(context.deposit_link, context?.preview.currency)})
                          </button>
                        ) : null}
                      </div>
                      {appointmentId && context?.deposit_link ? <p className="text-xs text-slate-500">Con el adelanto la cita queda reservada; el resto se cobra el día de la cita.</p> : null}
                    </div>
                  )}
                </div>
              )}

              {qr && (
                <div className="flex items-start gap-4 rounded-xl border border-slate-200 p-4" data-qr={method}>
                  <img src={qr.image} alt={`QR de ${method === 'yape' ? 'Yape' : 'Plin'}`} className="w-32 h-32 object-contain rounded-lg border border-slate-100 bg-white" />
                  <div className="text-sm text-slate-600 space-y-1">
                    <span className="block font-bold text-brand-ink">Que {vocab.pick('client', 'el', 'la')} {vocab.client.toLowerCase()} escanee este QR</span>
                    {qr.holder && <span className="block text-xs">A nombre de {qr.holder}</span>}
                    <span className="block text-xs">Debe pagar {money(amountNumber, context?.sale?.currency ?? context?.preview.currency)}. Luego escribe el número de operación que le aparece.</span>
                  </div>
                </div>
              )}

              {cashClosed && (
                <p data-cash-closed className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                  La caja de esta sede está cerrada: no se puede cobrar en efectivo.{' '}
                  <Link href="/cash" className="font-semibold underline underline-offset-2 hover:text-brand-ink">Abrir caja</Link>
                </p>
              )}

              {isGiftCard && loyalty && loyalty.customer_gift_cards.length > 0 && (
                <div className="rounded-xl border border-brand-soft bg-brand-soft/10 p-3.5 space-y-2">
                  <span className="block text-xs font-bold text-brand-ink">Gift cards vigentes {vocab.pick('client', 'del', 'de la')} {vocab.client.toLowerCase()}:</span>
                  <div className="flex flex-wrap gap-2">
                    {loyalty.customer_gift_cards.map((gc) => {
                      const activeCard = reference.toUpperCase() === gc.code.toUpperCase();
                      return (
                        <button
                          key={gc.id}
                          type="button"
                          onClick={() => {
                            setReference(gc.code);
                            setAmount(Math.min(balance, gc.balance).toFixed(2));
                          }}
                          className={`px-3 py-1.5 rounded-lg border text-xs font-semibold transition-colors ${
                            activeCard ? 'bg-brand text-white border-brand' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'
                          }`}
                        >
                          {gc.code} · saldo {money(gc.balance, context?.sale?.currency ?? context?.preview.currency)}
                        </button>
                      );
                    })}
                  </div>
                </div>
              )}

              {isCredit && (
                <p data-credit-note className="rounded-xl border border-brand-soft bg-brand-soft/10 p-3.5 text-xs text-slate-700">
                  {vocab.pick('client', 'El', 'La')} {vocab.client.toLowerCase()} tiene <strong className="text-brand-ink">{money(creditBalance, context?.sale?.currency ?? context?.preview.currency)}</strong> de saldo a favor. Si no cubre el total, cobra el resto con otro medio.
                </p>
              )}

              {isPoints && pointsInfo && (
                <div className="rounded-xl border border-brand-soft bg-brand-soft/10 p-3.5 space-y-1 text-xs text-slate-700">
                  <div className="flex items-center justify-between font-bold text-brand-ink">
                    <span>Canje de puntos de fidelización</span>
                    <span>{pointsInfo.balance} pts disponibles ({money(pointsInfo.redeemable_value, context?.sale?.currency ?? context?.preview.currency)})</span>
                  </div>
                  <p className="text-slate-600">
                    Se descontarán <strong className="text-brand-ink">{pointsNeeded} {pointsNeeded === 1 ? 'punto' : 'puntos'}</strong> ({money(pointsInfo.point_value, context?.sale?.currency ?? context?.preview.currency)} por punto). Si no cubre el total, podrás cobrar el resto con otro medio.
                  </p>
                </div>
              )}

              {!isLink && <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className={labelClass} htmlFor="charge-amount">Monto a cobrar *</label>
                  <input
                    id="charge-amount"
                    inputMode="decimal"
                    required
                    readOnly={!allowPartial}
                    className={`${inputClass} ${allowPartial ? '' : 'bg-slate-50 text-slate-600'}`}
                    value={amount}
                    onChange={(e) => setAmount(cleanAmount(e.target.value))}
                  />
                  <p className="text-xs text-slate-500 mt-1.5">
                    {allowPartial ? `Falta cobrar: ${money(balance, context?.sale?.currency ?? context?.preview.currency)}. Puedes cobrar una parte.` : 'Tu empresa cobra el total de una vez.'}
                  </p>
                </div>

                {isCash ? (
                  <div>
                    <label className={labelClass} htmlFor="charge-received">Recibido</label>
                    <input id="charge-received" inputMode="decimal" placeholder={amount || '0.00'} className={inputClass} value={received} onChange={(e) => setReceived(cleanAmount(e.target.value))} />
                    <p className="text-xs mt-1.5 font-semibold text-brand-accent" data-change>Vuelto: {money(change, context?.sale?.currency ?? context?.preview.currency)}</p>
                  </div>
                ) : isPoints ? (
                  <div>
                    <span className={labelClass}>Puntos a descontar</span>
                    <div className={`${inputClass} bg-slate-50 text-slate-700 font-semibold flex items-center justify-between`}>
                      <span>{pointsNeeded} pts</span>
                      <span className="text-xs text-slate-500">Quedan {Math.max(0, (pointsInfo?.balance ?? 0) - pointsNeeded)} pts</span>
                    </div>
                  </div>
                ) : needsReference ? (
                  <div>
                    <label className={labelClass} htmlFor="charge-reference">{isGiftCard ? 'Código de gift card *' : 'N.º de operación *'}</label>
                    <input
                      id="charge-reference"
                      required
                      maxLength={190}
                      placeholder={isGiftCard ? 'Ej. GC-ABCD12' : method === 'card' ? 'Voucher del POS' : 'Código de la operación'}
                      className={`${inputClass} ${isGiftCard ? 'uppercase font-mono' : ''}`}
                      value={reference}
                      aria-invalid={referenceMissing || undefined}
                      onChange={(e) => { setReferenceMissing(false); setReference(isGiftCard ? e.target.value.toUpperCase().replace(/\s/g, '') : e.target.value); }}
                    />
                  </div>
                ) : null}
              </div>}

              {!isLink && isCash && context.cash.sessions.length > 1 && (
                <Select
                  label="Caja"
                  placeholder="La caja que tienes abierta"
                  value={sessionId}
                  onChange={(e) => setSessionId(String(e.target.value))}
                  options={context.cash.sessions.map((s) => ({ value: s.id, label: cashLabel(s) }))}
                />
              )}
              {!isLink && isCash && context.cash.sessions.length === 1 && <p data-cash-target className="text-xs text-slate-500">Entra a {cashLabel(context.cash.sessions[0])}.</p>}

              {!sale && (
                <div data-coupon>
                  <label className={labelClass} htmlFor="charge-coupon">Cupón</label>
                  {appliedCoupon ? (
                    <div className="flex items-center justify-between gap-3 border border-emerald-200 bg-emerald-50/60 rounded-lg px-3.5 py-2.5">
                      <span className="min-w-0">
                        <span className="block text-sm font-bold text-emerald-800">{appliedCoupon.code} · descuenta {money(appliedCoupon.discount, context?.sale?.currency ?? context?.preview.currency)}</span>
                        {appliedCoupon.description && <span className="block text-xs text-emerald-700 truncate">{appliedCoupon.description}</span>}
                      </span>
                      <button type="button" data-coupon-remove disabled={checkingCoupon} onClick={() => applyCoupon('')} className="flex items-center gap-1 text-xs font-semibold text-slate-600 hover:text-red-600 transition-colors shrink-0">
                        <X size={13} /> Quitar
                      </button>
                    </div>
                  ) : (
                    <div className="flex items-center gap-2">
                      <input
                        id="charge-coupon"
                        maxLength={40}
                        placeholder={`Código que trae ${vocab.pick('client', 'el', 'la')} ${vocab.client.toLowerCase()}`}
                        className={`${inputClass} uppercase placeholder:normal-case`}
                        value={couponInput}
                        onChange={(e) => { setCouponInput(e.target.value.toUpperCase().replace(/\s/g, '')); setCouponError(''); }}
                        onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); if (couponInput) applyCoupon(couponInput); } }}
                      />
                      <button type="button" data-coupon-apply disabled={!couponInput || checkingCoupon} onClick={() => applyCoupon(couponInput)} className="shrink-0 px-4 py-2.5 text-sm font-semibold border border-slate-200 rounded-lg text-slate-700 hover:bg-slate-50 transition-colors disabled:opacity-50">
                        {checkingCoupon ? 'Revisando...' : 'Aplicar'}
                      </button>
                    </div>
                  )}
                  {couponError && <p role="alert" data-coupon-error className="text-xs text-red-600 mt-1.5">{couponError}</p>}
                </div>
              )}

              {isLink ? null : completes && context?.auto_issue === false ? (
                <p className="text-xs text-slate-500" data-no-auto-issue>Tu empresa emite el comprobante aparte: después de cobrar, usa «Emitir comprobante».</p>
              ) : completes ? docFields : (
                <p className="text-xs text-slate-500">El comprobante se emite con el pago que completa el total.</p>
              )}

              <DrawerFooter look="modern" onCancel={onClose} cancelLabel="Cerrar" saving={saving} disabled={cashClosed || amountNumber <= 0} submitData={{ 'data-pay': true }} savingLabel="Registrando..." submitLabel={isLink ? undefined : `Cobrar ${money(amountNumber, context?.sale?.currency ?? context?.preview.currency)}`} />
            </form>
          )}

          {paidSale && justPaid && <NextVisitCard key={paidSale.id} saleId={paidSale.id} />}

          {sale && sale.payments.length > 0 && <PaymentsList context={context} sale={sale} />}

          {invoice && <InvoiceCard context={context} invoice={invoice} />}

          {paidSale && paidSale.free && (
            <p className="text-sm text-slate-600 rounded-2xl border border-slate-200 bg-slate-50 p-4" data-free-sale>Venta sin cobro: no se cobró nada por lo vendido, así que no lleva boleta ni factura.</p>
          )}

          {paidSale && !paidSale.invoice && !paidSale.free && (
            <section className="rounded-2xl border border-amber-200 bg-amber-50/60 p-5 space-y-4">
              <p className="text-sm text-amber-800">Esta venta está pagada pero aún no tiene comprobante.</p>
              {docFields}
              <div className="flex justify-end">
                <Button type="button" data-issue disabled={saving} onClick={issueInvoice} variant="primary">
                  {saving ? 'Emitiendo...' : 'Emitir comprobante'}
                </Button>
              </div>
            </section>
          )}
        </div>
      )}
    </FormDrawer>
  );
}
