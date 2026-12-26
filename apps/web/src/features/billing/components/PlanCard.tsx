'use client';

import SectionTitle from '@/app/components/common/SectionTitle';
import Badge from '@/app/components/common/Badge';
import OptionCard from '@/app/components/common/OptionCard';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { PagedList } from '@/app/components/common/Pager';
import { useCallback, useEffect, useState } from 'react';
import { AlertTriangle, CreditCard, FileText, History, Loader2, Repeat, Rocket, TicketPercent, Undo2 } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import { apiError, formatDate } from '@/features/appointments/appointments';
import { money, momentOf } from '@/features/sales/sales';
import PayPlanDrawer from './PayPlanDrawer';
import CancelPlan, { DownloadAllButton } from './CancelPlan';
import ReceiptButton from './ReceiptButton';
import PlanChangePreview from './PlanChangePreview';
import BillingDetailsDrawer from './BillingDetailsDrawer';
import PlanAddons from './PlanAddons';
import { CulqiClosed, openCulqi } from '../culqi';
import type { TransferTarget } from './PayPlanDrawer';
import { BILLING_STATES, INVOICE_REASONS, PAYMENT_KINDS, PAYMENT_STATUS, cardLabel, cycleLabel, providerLabel, asClause, transferAllowed, type BillingPayload, type CulqiAction, type PlanPreview } from '../billing';
import type { FacturacionSchemas } from '@/types/panel';

const card = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs';
const shortDate = (date: string | null | undefined) => (date ? formatDate(date, { day: 'numeric', month: 'long', year: 'numeric' }) : '');

export default function PlanCard({ onChanged }: { onChanged?: () => void } = {}) {
  const { refetchUser } = useAuth();
  const [data, setData] = useState<BillingPayload | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState('');
  const [panel, setPanel] = useState<'' | 'plans' | 'history' | 'pay' | 'coupon' | 'details'>('');
  const [preview, setPreview] = useState<PlanPreview | null>(null);
  const [extras, setExtras] = useState<string[]>([]);
  const chosenExtras = extras.filter((id) => (preview?.addon_offers ?? []).some((offer) => offer.id === id));
  const [yearlyTransfer, setYearlyTransfer] = useState<TransferTarget | null>(null);
  const [couponCode, setCouponCode] = useState('');
  const [couponError, setCouponError] = useState('');
  const [choice, setChoice] = useState<{ plan: string; cycle: 'monthly' | 'yearly' }>({ plan: '', cycle: 'monthly' });
  const [confirmCancel, setConfirmCancel] = useState(false);

  const load = useCallback((sync = false) => {
    return api.get<FacturacionSchemas['BillingPayload']>('/billing', { params: sync ? { sync: 1 } : {} })
      .then((res) => { setData(res.data); setError(''); return res.data as BillingPayload; })
      .catch((err) => { setError(apiError(err, 'No se pudo cargar tu plan.')); return null; });
  }, []);

  useEffect(() => {
    const params = new URLSearchParams(window.location.search);
    const back = params.get('plan');
    if (params.get('tab') === 'plan' || back) setTimeout(() => document.getElementById('plan')?.scrollIntoView({ behavior: 'smooth', block: 'start' }), 300);
    if (params.get('bienvenida') === '1') {
      setNotice('Te damos la bienvenida. Tu prueba gratis ya empezó y no necesita tarjeta. Cuando quieras quedarte, pulsa "Activar mi plan".');
      window.history.replaceState(null, '', '/companies');
    }
    if (!back) { load(); return; }

    setNotice('Revisando tu pago...');
    load(true).then((payload) => {
      refetchUser();
      if (!payload) return;
      const last = payload.history[0];
      const charged = back === 'tarjeta' && last?.kind === 'charge';
      setNotice(last?.status === 'paid'
        ? charged ? 'Listo: guardamos tu tarjeta y cobramos el plan. Tu plan quedó al día.' : back === 'complemento' ? 'Listo: recibimos tu pago y el complemento ya está en tu plan.' : back === 'tarjeta' ? 'Listo: tu tarjeta quedó guardada.' : 'Listo: recibimos tu pago y tu plan quedó activo.'
        : last?.status === 'failed'
          ? ''
          : 'La pasarela aún no nos confirma. Si ya pagaste, en unos minutos se verá aquí.');
      if (last?.status === 'failed') setError(charged ? `Guardamos tu tarjeta, pero el cobro no pasó: ${asClause(last.message ?? 'la tarjeta fue rechazada')}.` : last.message ?? (back === 'tarjeta' ? 'La tarjeta no se pudo guardar. Prueba con otra.' : 'El pago fue rechazado. Inténtalo con otro medio.'));
      window.history.replaceState(null, '', '/companies');
    });
  }, [load, refetchUser]);

  if (!data) {
    return (
      <section id="plan" className={`${card} p-6 space-y-3`} data-card="plan">
        <SectionTitle><CreditCard size={16} className="text-brand-accent" /> Tu plan</SectionTitle>
        <p className={`text-sm ${error ? 'text-red-600' : 'text-slate-500'}`}>{error || 'Cargando tu plan...'}</p>
      </section>
    );
  }

  const { billing } = data;
  const state = BILLING_STATES[billing.state] ?? BILLING_STATES.none;
  const cardText = cardLabel(billing.card);
  const authorized = billing.card?.status === 'authorized';
  const paid = billing.price > 0 && !billing.free;
  const overdue = billing.overdue ?? null;
  const canAct = billing.can_pay && billing.online;
  const cardMethod = billing.methods?.card ?? billing.online;
  const transferNow = transferAllowed(billing, billing.pending_plan?.billing_cycle ?? billing.billing_cycle);
  const showActivate = canAct && paid && billing.state === 'trial' && (cardMethod || transferNow);
  const showPay = canAct && paid && !billing.review && billing.state !== 'trial' && (['grace', 'locked'].includes(billing.state) || (!authorized && billing.state === 'active'));
  const showCard = canAct && paid && cardMethod && (billing.state !== 'trial' || authorized);

  const finish = async (res: { data: Record<string, unknown> }) => {
    if (typeof res.data.checkout_url === 'string') {
      window.location.href = res.data.checkout_url;
      return true;
    }
    if (typeof res.data.message === 'string') {
      if (res.data.charge_failed) setError(res.data.message);
      else setNotice(res.data.message);
    }
    if (res.data.billing) setData(res.data as unknown as BillingPayload);
    else await load();
    setPanel('');
    await refetchUser();
    return false;
  };

  const runCulqi = async (culqi: CulqiAction) => {
    let token: string;
    try {
      token = await openCulqi(culqi);
    } catch (err) {
      if (!(err instanceof CulqiClosed)) setError(err instanceof Error ? err.message : 'No se pudo abrir el formulario de Culqi.');
      await load();
      return;
    }
    setNotice(culqi.action === 'card' ? 'Guardando tu tarjeta...' : 'Confirmando tu pago...');
    const res = await api.post('/billing/culqi', { payment_id: culqi.payment_id, token });
    setNotice('');
    await finish(res);
  };

  const go = async (action: string, path: string, body?: object) => {
    try {
      setBusy(action);
      setError('');
      setNotice('');
      const res = await api.post(path, body ?? {});
      if (res.data.culqi) {
        setPanel('');
        await runCulqi(res.data.culqi as CulqiAction);
        return;
      }
      await finish(res);
    } catch (err) {
      setNotice('');
      setError(apiError(err, 'No se pudo completar. Inténtalo de nuevo.'));
    } finally {
      setBusy('');
    }
  };

  const startPay = () => (billing.methods?.transfer ? setPanel('pay') : go('pay', '/billing/pay'));
  const startActivate = () => (transferNow ? setPanel('pay') : go('activate', '/billing/activate'));

  const applyCoupon = async () => {
    try {
      setBusy('coupon');
      setCouponError('');
      const res = await api.post<FacturacionSchemas['BillingWithMessage']>('/billing/coupon', { code: couponCode });
      setData(res.data);
      setPanel('');
      setNotice(res.data.message);
    } catch (err) {
      setCouponError(apiError(err, 'No se pudo aplicar el cupón.'));
    } finally {
      setBusy('');
    }
  };

  const openPlans = () => {
    setChoice({ plan: billing.pending_plan?.id ?? billing.plan?.id ?? data.plans[0]?.id ?? '', cycle: billing.pending_plan?.billing_cycle ?? billing.billing_cycle ?? 'monthly' });
    setPreview(null);
    setPanel('plans');
  };

  const summary = (() => {
    const real = billing.charge ?? billing.price;
    const price = `${money(real, billing.plan?.currency)} ${cycleLabel(billing.billing_cycle)}${Number(real) !== Number(billing.price) ? ` (precio del plan ${money(billing.price, billing.plan?.currency)}, con tus descuentos y complementos)` : ''}`;
    const leaving = billing.cancellation?.scheduled;
    if (!billing.can_pay) {
      if (billing.state === 'trial') return `Prueba gratis hasta el ${shortDate(billing.ends_at)}.`;
      if (billing.state === 'active') return billing.ends_at ? `Vigente hasta el ${shortDate(billing.ends_at)}.` : 'Plan activo.';
      if (billing.state === 'grace') return `Venció el ${shortDate(billing.ends_at)}. Avísale a quien administra el plan para que lo pague.`;
      return billing.message ?? '';
    }
    if (leaving && (billing.state === 'trial' || billing.state === 'active')) {
      return `${price}. Pediste la baja: todo sigue funcionando hasta el ${new Date(leaving.effective_at).toLocaleDateString('es-PE', { day: 'numeric', month: 'long', year: 'numeric' })} y no se cobra otro periodo.`;
    }
    switch (billing.state) {
      case 'trial': {
        const left = billing.trial_days_left;
        const days = left === null || left === undefined ? '' : left <= 1 ? ' (último día)' : ` (quedan ${left} ${left === 1 ? 'día' : 'días'})`;
        if (!paid) return `Prueba gratis hasta el ${shortDate(billing.ends_at)}${days}.`;
        return `Prueba gratis hasta el ${shortDate(billing.ends_at)}${days}. ${authorized ? `Ese día se cobran ${price} a tu tarjeta.` : `Para seguir después, activa tu plan de ${price}: no se cobra nada hasta que lo actives.`}`;
      }
      case 'active':
        if (billing.free) return 'Plan sin costo.';
        if (!billing.ends_at) return `${price}. Sin fecha de vencimiento por ahora.`;
        return `${price}. Vigente hasta el ${shortDate(billing.ends_at)}. ${authorized ? 'Se renueva solo con tu tarjeta.' : 'Paga antes de esa fecha para que no se interrumpa.'}`;
      case 'grace':
        return `Venció el ${shortDate(billing.ends_at)}${overdue?.amount ? `: debes ${money(overdue.amount, billing.plan?.currency)}` : ''}. Págalo antes del ${shortDate(overdue?.readonly_on ?? billing.grace_ends_at)} para que tu empresa no quede en solo lectura.`;
      default:
        return billing.message ?? '';
    }
  })();

  const chosenPlan = data.plans.find((plan) => plan.id === choice.plan);
  const freeMonths = chosenPlan?.free_months ?? Math.max(0, ...data.plans.map((plan) => plan.free_months ?? 0));

  const plansHint = billing.state === 'trial'
    ? 'Sigues en tu prueba gratis con el plan que elijas. Se cobra recién cuando lo actives.'
    : ['grace', 'locked'].includes(billing.state)
      ? 'Pagas el plan nuevo ahora y empieza de inmediato.'
      : 'El plan nuevo empieza en el próximo periodo, cuando termine el que ya pagaste.';

  return (
    <section id="plan" className={`${card} p-6 space-y-4`} data-card="plan" data-billing-state={billing.state}>
      <SectionTitle><CreditCard size={16} className="text-brand-accent" /> Tu plan</SectionTitle>
      <div className="flex items-center justify-between gap-3">
        <span className="text-2xl font-black text-brand-ink tracking-tight">{billing.plan?.name ?? 'Sin plan'}</span>
        <Badge tone={state.badge} nowrap>{billing.reason === 'canceled' ? 'Cancelado' : state.label}</Badge>
      </div>
      <p className="text-sm text-slate-600" data-billing-summary>{summary}</p>

      {billing.pending_plan && (
        <p className="text-xs text-slate-600 bg-slate-50 border border-slate-200 rounded-lg px-3 py-2" data-pending-plan>
          Desde el próximo periodo: plan {billing.pending_plan.name}, {money(billing.pending_plan.price, billing.plan?.currency)} {cycleLabel(billing.pending_plan.billing_cycle)}.
          {billing.can_pay && (
            <button type="button" data-pending-cancel disabled={busy !== ''} onClick={() => go('pending', '/billing/plan/cancel')} className="ml-2 inline-flex items-center gap-1 font-semibold text-brand-accent hover:text-brand-ink">
              {busy === 'pending' ? <Loader2 size={12} className="animate-spin" /> : <Undo2 size={12} />} Anular el cambio
            </button>
          )}
        </p>
      )}

      {paid && billing.can_pay && (
        <div className="flex items-center gap-2 text-sm" data-card-status>
          <CreditCard size={15} className="text-slate-500 shrink-0" />
          {cardText ? <span className="font-semibold text-slate-800">{cardText}</span> : <span className="text-slate-500">Sin tarjeta guardada para el cobro automático</span>}
        </div>
      )}

      {paid && billing.can_pay && billing.card?.expiry?.text && (
        <p className={`flex items-start gap-2 text-xs rounded-lg px-3 py-2 border ${billing.card.expiry.state === 'expired' ? 'text-rose-700 bg-rose-50 border-rose-100' : 'text-amber-800 bg-amber-50 border-amber-200'}`} data-card-expiry={billing.card.expiry.state}>
          <AlertTriangle size={14} className="shrink-0 mt-0.5" />
          <span>{billing.card.expiry.text}</span>
        </p>
      )}

      {overdue?.last_failure && (
        <p className="flex items-start gap-2 text-xs text-rose-700 bg-rose-50 border border-rose-100 rounded-lg px-3 py-2" data-charge-failed>
          <AlertTriangle size={14} className="shrink-0 mt-0.5" />
          <span>El último intento de cobro no pasó: {asClause(overdue.last_failure)}. {billing.can_pay ? 'Cambia la tarjeta o paga ahora.' : 'El administrador puede cambiar la tarjeta o pagar ahora.'}</span>
        </p>
      )}

      {billing.can_pay && overdue?.amount ? (
        <div className="grid grid-cols-2 gap-2" data-overdue-total>
          <div className="rounded-xl bg-rose-50 border border-rose-100 px-3 py-2">
            <span className="block text-[11px] font-bold text-rose-700 uppercase tracking-wider">Total vencido</span>
            <span className="block text-lg font-black text-rose-800 tabular-nums">{money(overdue.amount, billing.plan?.currency)}</span>
            {overdue.since && <span className="block text-xs text-rose-700">Desde el {shortDate(overdue.since)}</span>}
          </div>
          <div className="rounded-xl bg-slate-50 border border-slate-200 px-3 py-2">
            <span className="block text-[11px] font-bold text-slate-600 uppercase tracking-wider">{billing.state === 'locked' ? 'En solo lectura' : 'Solo lectura en'}</span>
            <span className="block text-lg font-black text-brand-ink">{billing.state === 'locked' ? 'Ya' : overdue.days_to_readonly ? `${overdue.days_to_readonly} ${overdue.days_to_readonly === 1 ? 'día' : 'días'}` : 'Hoy'}</span>
            {overdue.readonly_on && billing.state !== 'locked' && <span className="block text-xs text-slate-500">El {shortDate(overdue.readonly_on)}</span>}
          </div>
        </div>
      ) : null}

      {billing.state === 'locked' && overdue?.cancel_on && (
        <p className="text-xs text-rose-700 bg-rose-50 border border-rose-100 rounded-lg px-3 py-2" data-cancel-warning>
          Si no se paga antes del {shortDate(overdue.cancel_on)}, el plan se cancelará. Tus datos se conservan igual.
        </p>
      )}

      {billing.review && (
        <p className="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2" data-transfer-review>
          Comprobante en revisión: {money(billing.review.amount, billing.review.currency)} por {billing.review.method}, operación {billing.review.operation_number}, enviado {momentOf(billing.review.sent_at)}{billing.review.period ? `; cubrirá del ${shortDate(billing.review.period[0])} al ${shortDate(billing.review.period[1])}` : ''}. Te avisaremos cuando lo confirmemos.
        </p>
      )}

      {!billing.review && billing.rejected && (
        <p className="text-xs text-rose-700 bg-rose-50 border border-rose-100 rounded-lg px-3 py-2" data-transfer-rejected>
          No pudimos confirmar tu pago de {money(billing.rejected.amount, billing.rejected.currency)}: {billing.rejected.message} Puedes volver a enviarlo con &quot;Pagar ahora&quot;.
        </p>
      )}

      {billing.simulated && (
        <p className="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">Cobro simulado: estas son las pruebas del sistema y no se mueve dinero.</p>
      )}

      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />

      {billing.can_pay ? (
        billing.online ? (
          <div className="flex flex-wrap gap-2">
            {showActivate && (
              <button type="button" data-billing-activate disabled={busy !== ''} onClick={startActivate} className="flex items-center gap-1.5 px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover shadow-sm transition-colors disabled:opacity-50">
                {busy === 'activate' ? <Loader2 size={15} className="animate-spin" /> : <Rocket size={15} />} Activar mi plan
              </button>
            )}
            {showPay && (
              <button type="button" data-billing-pay disabled={busy !== ''} onClick={startPay} className="flex items-center gap-1.5 px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover shadow-sm transition-colors disabled:opacity-50">
                {busy === 'pay' ? <Loader2 size={15} className="animate-spin" /> : null} Pagar ahora
              </button>
            )}
            {showCard && (
              <button type="button" data-billing-card disabled={busy !== ''} onClick={() => go('card', '/billing/card')} className={`flex items-center gap-1.5 px-4 py-2.5 text-sm rounded-xl transition-colors disabled:opacity-50 ${authorized || showPay ? 'font-semibold text-slate-700 border border-slate-200 hover:bg-slate-50' : 'font-bold bg-brand text-white hover:bg-brand-hover shadow-sm'}`}>
                {busy === 'card' ? <Loader2 size={15} className="animate-spin" /> : <CreditCard size={15} />} {authorized ? 'Cambiar tarjeta' : 'Guardar tarjeta'}
              </button>
            )}
            <button type="button" data-billing-plans disabled={busy !== ''} onClick={openPlans} className="flex items-center gap-1.5 px-4 py-2.5 text-sm font-semibold text-slate-700 border border-slate-200 rounded-xl hover:bg-slate-50 transition-colors">
              <Repeat size={15} /> Cambiar plan
            </button>
            <button type="button" data-billing-history onClick={() => setPanel('history')} className="flex items-center gap-1.5 px-4 py-2.5 text-sm font-semibold text-slate-700 border border-slate-200 rounded-xl hover:bg-slate-50 transition-colors">
              <History size={15} /> Ver pagos
            </button>
            {data.billing_details && (
              <button type="button" data-billing-details onClick={() => setPanel('details')} className="flex items-center gap-1.5 px-4 py-2.5 text-sm font-semibold text-slate-700 border border-slate-200 rounded-xl hover:bg-slate-50 transition-colors">
                <FileText size={15} /> Boleta o factura
              </button>
            )}
          </div>
        ) : (
          <p className="text-xs text-slate-500">Para pagar o cambiar de plan, escribe a soporte de la plataforma.</p>
        )
      ) : (
        <p className="text-xs text-slate-500">Quien administra el plan de tu empresa lo paga y lo cambia.</p>
      )}

      {showCard && authorized && ['grace', 'locked'].includes(billing.state) && (
        <p className="text-xs text-slate-500">Si cambias la tarjeta, cobramos lo vencido al momento.</p>
      )}

      {authorized && canAct && (
        confirmCancel ? (
          <div className="flex flex-wrap items-center gap-2 text-xs" data-cancel-confirm>
            <span className="text-slate-600">¿Dejar de cobrar el plan a tu tarjeta? Tendrás que pagar cada periodo con &quot;Pagar ahora&quot;.</span>
            <button type="button" data-cancel-yes disabled={busy !== ''} onClick={() => { setConfirmCancel(false); go('cancel', '/billing/cancel-card'); }} className="px-3 py-1.5 font-semibold text-rose-700 border border-rose-200 rounded-lg hover:bg-rose-50">Sí, dejar de cobrar</button>
            <button type="button" onClick={() => setConfirmCancel(false)} className="px-3 py-1.5 font-semibold text-slate-600 hover:bg-slate-50 rounded-lg">No</button>
          </div>
        ) : (
          <button type="button" data-cancel-card onClick={() => setConfirmCancel(true)} className="text-xs font-semibold text-rose-700 hover:underline">Cancelar el cobro automático</button>
        )
      )}

      {billing.can_pay && billing.cancellation?.discount && (
        <p className="text-xs text-emerald-700" data-plan-discount>Tienes {billing.cancellation.discount.percent} % de descuento por {billing.cancellation.discount.cycles} {billing.cancellation.discount.cycles === 1 ? 'mes más' : 'meses más'}.</p>
      )}

      {billing.coupon ? (
        <p className="flex items-center gap-1.5 text-xs text-emerald-700" data-plan-coupon><TicketPercent size={14} className="shrink-0" /> Cupón {billing.coupon.code}: {billing.coupon.text} en tus próximos cobros.</p>
      ) : billing.can_pay && billing.coupons && billing.reason !== 'canceled' && !billing.free && (
        <button type="button" data-plan-coupon-open onClick={() => { setCouponError(''); setCouponCode(''); setPanel('coupon'); }} className="inline-flex items-center gap-1.5 text-xs font-semibold text-brand-accent hover:text-brand-ink cursor-pointer">
          <TicketPercent size={14} /> Tengo un cupón
        </button>
      )}

      <FormDrawer isOpen={panel === 'coupon'} onClose={() => setPanel('')} title="Usar un cupón" subtitle={billing.plan?.name} icon={<TicketPercent size={18} />}>
        <div className="space-y-4" data-coupon-panel>
          <div>
            <label className="block text-sm font-semibold text-slate-700 mb-1.5" htmlFor="plan-coupon-code">Código del cupón</label>
            <input id="plan-coupon-code" maxLength={30} value={couponCode} onChange={(e) => setCouponCode(e.target.value.toUpperCase().replace(/\s/g, ''))} className="w-full px-3.5 py-2.5 text-sm font-mono uppercase border border-slate-200 rounded-xl focus:outline-none focus:border-brand-accent" placeholder="Ej. FERIA20" />
          </div>
          <p className="text-xs text-slate-500">El descuento se aplica en tus próximos cobros del plan. Una empresa puede usar un cupón a la vez.</p>
          <ErrorAlert message={couponError} />
          <button type="button" data-coupon-apply disabled={busy !== '' || couponCode.length < 4} onClick={applyCoupon} className="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">
            {busy === 'coupon' && <Loader2 size={16} className="animate-spin" />} Aplicar cupón
          </button>
        </div>
      </FormDrawer>

      {billing.can_pay && billing.online && billing.addons && billing.reason !== 'canceled' && (
        <PlanAddons info={billing.addons} onDone={async (res) => { if (typeof res.message === 'string') setNotice(res.message); if (res.billing) setData(res as unknown as BillingPayload); else await load(); await refetchUser(); onChanged?.(); }} />
      )}

      {billing.can_pay && billing.cancellation && (
        <div className="pt-3 border-t border-slate-100">
          {billing.reason === 'canceled'
            ? <DownloadAllButton />
            : <CancelPlan info={billing.cancellation} currency={billing.plan?.currency} onChanged={async (message) => { setNotice(message); await load(); await refetchUser(); }} />}
        </div>
      )}

      <PayPlanDrawer
        open={panel === 'pay'}
        billing={billing}
        activate={billing.state === 'trial' && !yearlyTransfer}
        target={yearlyTransfer}
        onClose={() => { setPanel(''); setYearlyTransfer(null); }}
        onCard={() => { setPanel(''); if (billing.state === 'trial') go('activate', '/billing/activate'); else go('pay', '/billing/pay'); }}
        onSent={async (message) => { setPanel(''); setYearlyTransfer(null); setNotice(message); await load(); await refetchUser(); }}
      />

      <FormDrawer isOpen={panel === 'plans'} onClose={() => setPanel('')} title="Cambiar plan" subtitle="Elige el plan y cada cuánto pagarlo" icon={<Repeat size={18} />}>
        <div className="space-y-4" data-plans-panel>
          <div className="grid grid-cols-2 gap-2" role="radiogroup" aria-label="Cada cuánto pagar">
            {(['monthly', 'yearly'] as const).map((cycle) => (
              <OptionCard key={cycle} type="button" role="radio" aria-checked={choice.cycle === cycle} data-cycle={cycle} selected={choice.cycle === cycle} onClick={() => setChoice({ ...choice, cycle })} className="rounded-xl border px-3.5 py-2.5 text-sm font-bold text-brand-ink">
                {cycle === 'monthly' ? 'Cada mes' : 'Cada año'}
                {cycle === 'yearly' && freeMonths > 0 && <span className="block text-[11px] font-semibold text-emerald-700" data-free-months>{freeMonths === 1 ? '1 mes gratis' : `${freeMonths} meses gratis`}</span>}
              </OptionCard>
            ))}
          </div>
          <div className="space-y-2" role="radiogroup" aria-label="Plan">
            {data.plans.map((plan) => {
              const price = choice.cycle === 'yearly' ? plan.price_yearly : plan.price_monthly;
              const current = plan.id === billing.plan?.id && choice.cycle === billing.billing_cycle;
              return (
                <OptionCard key={plan.id} type="button" role="radio" aria-checked={choice.plan === plan.id} data-plan-option={plan.id} selected={choice.plan === plan.id} onClick={() => setChoice({ ...choice, plan: plan.id })} className="w-full text-left rounded-xl border px-4 py-3">
                  <span className="flex items-center justify-between gap-3">
                    <span className="text-sm font-bold text-brand-ink">{plan.name}{current ? ' · el tuyo' : ''}</span>
                    <span className="text-sm font-black text-brand-ink tabular-nums">{price > 0 ? `${money(price, plan.currency)} ${cycleLabel(choice.cycle)}` : 'Sin costo'}</span>
                  </span>
                  {plan.description && <span className="block text-xs text-slate-500 mt-1">{plan.description}</span>}
                  {(plan.limits ?? []).length > 0 && (
                    <span className="block text-[11px] text-slate-600 mt-1.5" data-plan-limits>
                      {(plan.limits ?? []).map((limit) => (limit.value === null || limit.value < 0 ? `${limit.label} sin límite` : `${limit.value.toLocaleString('es-PE')} ${limit.label}`)).join(' · ')}
                    </span>
                  )}
                </OptionCard>
              );
            })}
          </div>
          {panel === 'plans' && choice.plan ? <PlanChangePreview planId={choice.plan} cycle={choice.cycle} onPreview={setPreview} addons={extras} onAddons={setExtras} /> : null}
          {!preview && <p className="text-xs text-slate-500">{plansHint}</p>}
          <ErrorAlert message={error} />
          <button type="button" data-plan-confirm disabled={busy !== '' || !choice.plan || Boolean(preview?.blocked) || preview?.kind === 'same'} onClick={() => go('plan', '/billing/plan', { plan_id: choice.plan, billing_cycle: choice.cycle, ...(chosenExtras.length ? { addons: chosenExtras } : {}) })} className="w-full flex items-center justify-center gap-2 px-5 py-3 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover shadow-sm transition-colors disabled:opacity-50">
            {busy === 'plan' ? <Loader2 size={15} className="animate-spin" /> : null} {(preview?.kind === 'upgrade' || preview?.kind === 'yearly_now') && preview.immediate && preview.today > 0 ? `Pagar ${money(preview.today, preview.plan.currency)} y cambiar hoy` : preview?.transfer ? 'Confirmar para el próximo periodo' : 'Confirmar plan'}
          </button>
          {preview?.transfer && !preview.blocked && !billing.review && (
            <button type="button" data-plan-transfer disabled={busy !== ''} onClick={() => { setYearlyTransfer({ plan_id: preview.plan.id, plan_name: preview.plan.name, billing_cycle: 'yearly', amount: preview.transfer!.amount, intent: 'yearly_now' }); setPanel('pay'); }} className="w-full flex items-center justify-center gap-2 px-5 py-3 text-sm font-bold border border-brand text-brand-ink bg-white rounded-xl hover:bg-brand-soft/20 transition-colors disabled:opacity-50">
              Pagar {money(preview.transfer.amount, preview.plan.currency)} por transferencia y cambiar hoy
            </button>
          )}
        </div>
      </FormDrawer>

      {data.billing_details && (
        <BillingDetailsDrawer open={panel === 'details'} details={data.billing_details} onClose={() => setPanel('')} onSaved={async (message) => { setPanel(''); setNotice(message); await load(); }} />
      )}

      <FormDrawer isOpen={panel === 'history'} onClose={() => setPanel('')} title="Pagos del plan" subtitle="Lo pagado y los intentos de cobro" icon={<History size={18} />}>
        <div className="space-y-5" data-history-panel>
          <div className="space-y-2">
            <span className="block text-[11px] font-bold text-slate-600 uppercase tracking-wider">Periodos pagados</span>
            <div className="rounded-xl border border-slate-200 overflow-hidden flex flex-col">
              <PagedList
                items={data.invoices}
                empty="Todavía no hay pagos del plan."
                renderRow={(invoice) => (
                  <li key={invoice.id} className="flex items-center gap-3 px-4 py-3">
                    <span className="flex-1 min-w-0">
                      <span className="block text-sm font-semibold text-slate-800">{INVOICE_REASONS[invoice.reason ?? ''] ?? 'Pago'}</span>
                      <span className="block text-xs text-slate-500">{invoice.period_start && invoice.period_end ? `Del ${shortDate(invoice.period_start)} al ${shortDate(invoice.period_end)}` : shortDate(invoice.paid_at)}</span>
                      {invoice.document && (
                        <span className="block text-xs text-slate-600" data-plan-document>
                          {invoice.document.pdf_url ? <a href={invoice.document.pdf_url} target="_blank" rel="noopener" className="font-semibold text-brand-ink underline">{invoice.document.label}</a> : <span className="font-semibold">{invoice.document.label}</span>} · {invoice.document.state}
                          {invoice.document.xml_url && <> · <a href={invoice.document.xml_url} className="text-brand-ink underline">XML</a></>}
                          {invoice.document.cdr_url && <> · <a href={invoice.document.cdr_url} className="text-brand-ink underline">Constancia de SUNAT</a></>}
                        </span>
                      )}
                    </span>
                    <span className="text-right shrink-0">
                      <span className="block text-sm font-bold text-slate-800 tabular-nums">{money(invoice.amount, invoice.currency)}</span>
                      {Number(invoice.discount ?? 0) > 0 && <span className="block text-[11px] text-emerald-700 tabular-nums" data-invoice-discount>Descuento {money(invoice.discount, invoice.currency)}</span>}
                      <span className="block mt-0.5"><Badge tone={invoice.status && invoice.status !== 'paid' ? 'bg-slate-100 text-slate-600' : 'bg-emerald-50 text-emerald-700'} bold nowrap>{invoice.status_label ?? 'Pagado'}</Badge></span>
                    </span>
                    {billing.can_pay && <ReceiptButton path={`/billing/invoices/${invoice.id}/receipt`} />}
                  </li>
                )}
              />
            </div>
          </div>
          <div className="space-y-2">
            <span className="block text-[11px] font-bold text-slate-600 uppercase tracking-wider">Movimientos con la pasarela</span>
            <div className="rounded-xl border border-slate-200 overflow-hidden flex flex-col">
              <PagedList
                items={data.history}
                empty="Aún no hay movimientos."
                renderRow={(row) => (
                  <li key={row.id} className="flex items-center gap-3 px-4 py-3">
                    <Badge tone={PAYMENT_STATUS[row.status].badge} bold className="shrink-0">{PAYMENT_STATUS[row.status].label}</Badge>
                    <span className="flex-1 min-w-0">
                      <span className="block text-sm font-semibold text-slate-800 truncate">{row.concept ? `${row.concept} · ` : ''}{PAYMENT_KINDS[row.kind]}{row.kind !== 'transfer' ? ` · ${providerLabel(row.provider)}` : ''}</span>
                      <span className="block text-xs text-slate-500 truncate">{row.message ?? momentOf(row.at)}</span>
                    </span>
                    {row.kind !== 'card' && <span className="text-sm font-bold text-slate-800 tabular-nums">{money(row.amount, row.currency)}</span>}
                  </li>
                )}
              />
            </div>
          </div>
        </div>
      </FormDrawer>
    </section>
  );
}
