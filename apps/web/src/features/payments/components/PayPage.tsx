'use client';

import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import OfferPrice from '@/app/components/common/OfferPrice';
import Link from 'next/link';
import { useParams } from 'next/navigation';
import { AlertTriangle, CalendarCheck, CheckCircle2, Clock, CreditCard, Loader2, ShieldCheck, XCircle } from 'lucide-react';
import { api } from '@/lib/axios';
import { setCurrencies } from '@/lib/currency';
import { apiError, formatDate } from '@/features/appointments/appointments';
import { money, momentOf } from '@/features/sales/sales';
import { CulqiClosed, openCulqi, runCulqi3ds, type CulqiCheckoutConfig } from '@/features/billing/culqi';
import TransferPanel from './TransferPanel';
import { TrackingConsent } from '@/features/booking/components/BookingExtras';
import { loadTrackers, purchaseAlreadySent, readConsent, trackDepositPurchase } from '@/features/booking/tracking';
import { DEFAULT_BRAND, inkOn } from '@/lib/brand';

import type { PagosSchemas } from '@/types/panel';
type PublicLink = PagosSchemas['PublicPaymentLink'];

const minutesLeft = (iso: string) => Math.max(0, Math.round((new Date(iso).getTime() - Date.now()) / 60000));

export default function PayPage() {
  const params = useParams<{ token: string }>();
  const [returned, setReturned] = useState(false);
  const [fromPortal, setFromPortal] = useState(false);
  const [checking, setChecking] = useState(false);
  const [starting, setStarting] = useState(false);
  const [link, setLink] = useState<PublicLink | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState<'' | 'approved' | 'rejected'>('');
  const [way, setWay] = useState<'gateway' | 'transfer'>('gateway');
  const [sent, setSent] = useState('');
  const [, setTick] = useState(0);
  const [consent, setConsent] = useState<'all' | 'necessary' | null>(null);
  const conversionDone = useRef(false);

  const apply = (data: PublicLink) => {
    setCurrencies([data.currency_info], data.currency);
    setLink(data);
  };

  const load = useCallback((check = false) => {
    (check ? api.post<PagosSchemas['PublicPaymentLink']>(`/pay/${params.token}/check`) : api.get<PagosSchemas['PublicPaymentLink']>(`/pay/${params.token}`))
      .then((res) => { apply(res.data); setError(''); })
      .catch((err) => setError(apiError(err, 'No se pudo abrir este link de pago.')));
  }, [params.token]);

  useEffect(() => {
    const query = new URLSearchParams(window.location.search);
    const back = query.get('volver') === '1';
    const portalKey = `pay-from-portal:${params.token}`;
    if (query.get('desde') === 'portal') sessionStorage.setItem(portalKey, '1');
    setFromPortal(sessionStorage.getItem(portalKey) === '1');
    setReturned(back);
    setChecking(back);
    load(back);
  }, [load, params.token]);

  useEffect(() => {
    if (!checking || !link || link.status !== 'pending' || link.simulated) {
      if (link && link.status !== 'pending') setChecking(false);
      return;
    }
    let rounds = 0;
    const timer = setInterval(() => {
      rounds += 1;
      if (rounds > 15) { setChecking(false); clearInterval(timer); return; }
      load(true);
    }, 6000);
    return () => clearInterval(timer);
  }, [checking, link, load]);

  useEffect(() => {
    if (!link || link.status !== 'confirming') return;
    let rounds = 0;
    const timer = setInterval(() => {
      rounds += 1;
      if (rounds > 40) { clearInterval(timer); return; }
      load(true);
    }, 3000);
    return () => clearInterval(timer);
  }, [link, load]);

  const payWithCulqi = async (culqi: CulqiCheckoutConfig) => {
    let token: string;
    try {
      token = await openCulqi(culqi);
    } catch (err) {
      if (!(err instanceof CulqiClosed)) setError(err instanceof Error ? err.message : 'No se pudo abrir el formulario de pago.');
      setStarting(false);
      return;
    }
    try {
      setNotice('');
      let res = await api.post<PagosSchemas['PaymentAttempt']>(`/pay/${params.token}/culqi`, { token });
      if (res.data.result?.status === 'needs_3ds' && res.data.result.three_ds) {
        setNotice(res.data.result.message);
        let verified;
        try {
          verified = await runCulqi3ds(res.data.result.three_ds);
        } catch (err) {
          if (!(err instanceof CulqiClosed)) setError(err instanceof Error ? err.message : 'Tu banco no confirmó el pago.');
          setNotice('');
          return;
        }
        setNotice('');
        res = await api.post<PagosSchemas['PaymentAttempt']>(`/pay/${params.token}/culqi`, { token, authentication_3ds: verified.parameters, device: verified.device });
      }
      if (res.data.result?.checkout_url) {
        window.location.href = res.data.result.checkout_url;
        return;
      }
      apply(res.data.link);
      if (res.data.result?.status === 'refunded' || res.data.result?.status === 'to_refund') setError(res.data.result.message);
    } catch (err) {
      setError(apiError(err, 'El pago no se pudo completar. Inténtalo de nuevo.'));
      load();
    } finally {
      setStarting(false);
    }
  };

  const startPayment = async () => {
    try {
      setStarting(true);
      setError('');
      if (link?.culqi) {
        await payWithCulqi(link.culqi);
        return;
      }
      const res = await api.post<PagosSchemas['PaymentCheckout']>(`/pay/${params.token}/start`);
      window.location.href = res.data.checkout_url;
    } catch (err) {
      setError(apiError(err, 'No se pudo abrir el pago. Inténtalo de nuevo.'));
      setStarting(false);
      load();
    }
  };

  useEffect(() => {
    setConsent(readConsent());
  }, []);

  useEffect(() => {
    const conversion = link?.conversion;
    if (!conversion || link?.status !== 'paid' || conversion.sent || consent !== 'all' || conversionDone.current) return;
    if (purchaseAlreadySent(conversion.transaction_id)) return;
    conversionDone.current = true;
    loadTrackers(conversion.tracking);
    api.post<PagosSchemas['ConversionMark']>(`/pay/${params.token}/conversion`)
      .then((res) => { if (res.data?.send) trackDepositPurchase(conversion); })
      .catch(() => { conversionDone.current = false; });
  }, [link, consent, params.token]);

  useEffect(() => {
    const timer = setInterval(() => setTick((t) => t + 1), 30000);
    return () => clearInterval(timer);
  }, []);

  const simulate = async (result: 'approved' | 'rejected') => {
    try {
      setBusy(result);
      setError('');
      setNotice('');
      const res = await api.post<PagosSchemas['PaymentAttempt']>(`/pay/${params.token}/simulate`, { result });
      apply(res.data.link);
      if (res.data.result?.status === 'rejected') setNotice(res.data.result.message);
      if (res.data.result?.status === 'refunded' || res.data.result?.status === 'to_refund') setError(res.data.result.message);
    } catch (err: any) {
      const fresh: PublicLink | undefined = err?.response?.data?.link;
      if (fresh) apply(fresh);
      if (!fresh || fresh.status === 'pending') setError(err?.response?.data?.result?.message ?? apiError(err, 'No se pudo completar el pago.'));
    } finally {
      setBusy('');
    }
  };

  if (!link) {
    return (
      <div className="min-h-screen bg-app flex items-center justify-center px-4">
        <p className={`text-sm ${error ? 'text-red-600' : 'text-slate-500'}`}>{error || 'Abriendo el link de pago...'}</p>
      </div>
    );
  }

  const left = minutesLeft(link.expires_at);
  const accent = link.company.color || DEFAULT_BRAND.primary;
  const isDeposit = link.purpose === 'deposit';
  const onlyTransfer = link.gateway === 'transfer';
  const showTransfer = Boolean(link.transfer) && (onlyTransfer || way === 'transfer');

  return (
    <div className="min-h-screen bg-app py-10 px-4 font-sans" data-pay-page={link.status}>
      <div className="max-w-md mx-auto space-y-4">
        <header className="flex items-center gap-3">
          {link.company.logo
            ? <img src={link.company.logo} alt="" className="w-11 h-11 rounded-xl object-cover" />
            : <span className="w-11 h-11 rounded-xl flex items-center justify-center text-white font-black" style={{ background: accent, color: inkOn(accent) }}>{link.company.name.slice(0, 1)}</span>}
          <div>
            <span className="block text-base font-black text-brand-ink">{link.company.name}</span>
            <span className="block text-xs text-slate-500">{isDeposit ? 'Adelanto para reservar tu cita' : 'Link de pago'}</span>
          </div>
        </header>

        {link.simulated && (
          <p className="flex items-start gap-2 text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3" data-simulated>
            <AlertTriangle size={15} className="shrink-0 mt-0.5" />
            <span><span className="font-bold">Pago de prueba: no se cobra dinero.</span> Esta empresa aún no conecta su pasarela de pagos; los botones de abajo simulan lo que respondería la pasarela.</span>
          </p>
        )}

        <section className="bg-white rounded-3xl border border-slate-200/80 shadow-xs overflow-hidden">
          <div className="px-6 py-5 border-b border-slate-100">
            <span className="block text-xs font-bold text-slate-500">{isDeposit ? 'Adelanto' : 'Total a pagar'}</span>
            <span className="block text-4xl font-black text-brand-ink tabular-nums" data-pay-amount>{money(link.amount, link.currency)}</span>
            <span className="block text-sm text-slate-600 mt-1">{link.description}</span>
          </div>

          {link.booking && (
            <dl className="px-6 py-4 grid grid-cols-2 gap-x-4 gap-y-3 text-sm border-b border-slate-100" data-pay-booking>
              {([
                ['Servicio', link.booking.service],
                ['Cuándo', link.booking.starts_at ? `${formatDate(link.booking.starts_at.slice(0, 10), { weekday: 'long', day: 'numeric', month: 'long' })}, ${link.booking.starts_at.slice(11)}` : null],
                ['Con', link.booking.professional],
                ['Sede', link.booking.branch],
                ['Precio del servicio', link.booking.price !== null ? <OfferPrice price={link.booking.price} listPrice={link.booking.list_price} percent={link.booking.off_peak_percent} currency={link.currency} /> : null],
                ['Pagas en la sede', link.booking.price !== null ? money(Math.max(0, link.booking.price - link.amount), link.currency) : null],
              ] as [string, ReactNode][]).filter(([, value]) => value).map(([label, value]) => (
                <div key={label}>
                  <dt className="text-xs font-bold text-slate-500">{label}</dt>
                  <dd className="font-semibold text-slate-800 first-letter:uppercase">{value}</dd>
                </div>
              ))}
            </dl>
          )}

          <div className="px-6 py-5 space-y-4">
            {link.status === 'pending' && (
              <>
                {link.voucher?.status === 'rejected' && (
                  <p data-voucher-rejected className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3">
                    <b>No se aprobó tu comprobante.</b> {link.voucher.reason} Puedes enviar otro o pagar de otra forma.
                  </p>
                )}
                {isDeposit && (
                  <p className="flex items-start gap-2 text-xs text-brand-ink bg-brand-soft/15 border border-brand-soft/50 rounded-xl px-4 py-3" data-hold-warning>
                    <Clock size={15} className="shrink-0 mt-0.5" />
                    <span>{link.held_until && minutesLeft(link.held_until) > 0
                      ? `Te apartamos este horario por ${minutesLeft(link.held_until)} ${minutesLeft(link.held_until) === 1 ? 'minuto' : 'minutos'} mientras pagas. Si demoras más, otra persona puede tomarlo: en ese caso este link se anula y no se te cobra nada.`
                      : 'Ya pasaron los 10 minutos en que te apartamos el horario. Si sigue libre, al pagar te lo volvemos a apartar; si otra persona lo tomó, este link se anula y no se te cobra nada.'}</span>
                  </p>
                )}
                <p className="text-xs text-slate-500" data-expires>
                  {left > 90 ? `Este link vence el ${momentOf(link.expires_at)}.` : `Este link vence en ${left} ${left === 1 ? 'minuto' : 'minutos'}.`}
                </p>
                {link.rejected && !notice && <p className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3">Tu último intento fue rechazado. Puedes intentarlo de nuevo.</p>}
                {notice && <p role="status" data-pay-notice className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3">{notice}</p>}

                {link.transfer && !onlyTransfer && !link.locked && (
                  <div className="grid grid-cols-2 gap-1 p-1 rounded-xl bg-slate-100" role="tablist" data-pay-ways>
                    {([['gateway', link.simulated ? 'Pago de prueba' : `Con ${link.provider}`], ['transfer', 'Transferencia, Yape o Plin']] as const).map(([key, label]) => (
                      <button key={key} type="button" role="tab" aria-selected={way === key} data-pay-way={key} onClick={() => { setWay(key); setError(''); }} className={`px-3 py-2 text-xs font-bold rounded-lg transition-colors ${way === key ? 'bg-white text-brand-ink shadow-xs' : 'text-slate-500 hover:text-slate-700'}`}>
                        {label}
                      </button>
                    ))}
                  </div>
                )}

                {link.locked ? (
                  <p data-pay-locked className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3">Por ahora {link.company.name} no recibe reservas en línea. Comunícate con la sede para agendar.</p>
                ) : showTransfer && link.transfer ? (
                  <TransferPanel
                    token={params.token}
                    options={link.transfer}
                    accent={accent}
                    amountLabel={money(link.amount, link.currency)}
                    onSent={(fresh, message) => { apply(fresh as PublicLink); setNotice(''); setError(''); setSent(message); }}
                  />
                ) : onlyTransfer ? (
                  <p className="text-sm text-slate-600">Pídele a la empresa otra forma de pago.</p>
                ) : link.simulated ? (
                  <div className="space-y-2" data-simulate>
                    <button type="button" data-simulate-result="approved" disabled={busy !== ''} onClick={() => simulate('approved')} className="w-full flex items-center justify-center gap-2 px-5 py-3 text-sm font-bold text-white rounded-xl shadow-sm transition-colors disabled:opacity-50" style={{ background: accent, color: inkOn(accent) }}>
                      {busy === 'approved' ? <Loader2 size={16} className="animate-spin" /> : <CreditCard size={16} />} Simular pago aprobado
                    </button>
                    <button type="button" data-simulate-result="rejected" disabled={busy !== ''} onClick={() => simulate('rejected')} className="w-full px-5 py-3 text-sm font-semibold text-slate-700 border border-slate-200 bg-white rounded-xl hover:bg-slate-50 transition-colors disabled:opacity-50">
                      {busy === 'rejected' ? 'Enviando...' : 'Simular pago rechazado'}
                    </button>
                  </div>
                ) : checking ? (
                  <p data-pay-checking className="flex items-center gap-2 text-sm text-slate-600 bg-slate-50 border border-slate-200 rounded-xl px-4 py-3">
                    <Loader2 size={15} className="animate-spin shrink-0" /> Estamos confirmando tu pago con {link.provider}. No cierres esta página.
                  </p>
                ) : (
                  <div className="space-y-2" data-pay-gateway>
                    <button type="button" data-pay-start disabled={starting} onClick={startPayment} className="w-full flex items-center justify-center gap-2 px-5 py-3 text-sm font-bold text-white rounded-xl shadow-sm transition-colors disabled:opacity-50" style={{ background: accent, color: inkOn(accent) }}>
                      {starting ? <Loader2 size={16} className="animate-spin" /> : <CreditCard size={16} />} Pagar con {link.provider}
                    </button>
                    <p className="text-xs text-slate-500 text-center">{link.culqi ? `Escribes tu tarjeta en el formulario seguro de ${link.provider}, aquí mismo.` : `Pagas en la página segura de ${link.provider} y vuelves aquí.`} Los datos de tu tarjeta no pasan por {link.company.name}.</p>
                    {returned && <button type="button" data-pay-recheck onClick={() => { setChecking(true); load(true); }} className="w-full px-5 py-2.5 text-sm font-semibold text-slate-700 border border-slate-200 bg-white rounded-xl hover:bg-slate-50 transition-colors">Ya pagué: revisar otra vez</button>}
                  </div>
                )}
              </>
            )}

            {link.status === 'confirming' && (
              <div className="text-center space-y-2" data-pay-confirming>
                <span className="w-14 h-14 mx-auto rounded-full bg-sky-50 text-sky-600 flex items-center justify-center"><Loader2 size={28} className="animate-spin" /></span>
                <h1 className="text-lg font-black text-brand-ink">Recibimos tu pago</h1>
                <p className="text-sm text-slate-600">
                  Falta el aviso de {link.simulated ? 'la pasarela de prueba' : link.provider} que lo confirma. Suele tardar unos segundos: no pagues otra vez.
                  {isDeposit ? ' Tu horario queda apartado mientras tanto.' : ''}
                </p>
                <button type="button" data-pay-confirming-refresh onClick={() => load(true)} className="text-xs font-bold text-brand-accent hover:text-brand-ink">Revisar otra vez</button>
              </div>
            )}

            {link.status === 'review' && (
              <div className="text-center space-y-2" data-pay-review>
                <span className="w-14 h-14 mx-auto rounded-full bg-amber-50 text-amber-600 flex items-center justify-center"><Clock size={28} /></span>
                <h1 className="text-lg font-black text-brand-ink">Estamos revisando tu comprobante</h1>
                {sent && <p className="text-sm text-emerald-700">{sent}</p>}
                <p className="text-sm text-slate-600">
                  {link.company.name} revisará tu pago{link.voucher?.method ? ` a ${link.voucher.method}` : ''}{link.transfer?.review_text ? ` ${link.transfer.review_text}` : ''}.
                  {isDeposit && link.voucher?.held_until ? ` Tu horario está apartado hasta el ${momentOf(link.voucher.held_until)}; al aprobarlo, tu cita queda confirmada.` : ' Cuando lo apruebe, verás aquí el pago confirmado.'}
                </p>
                <button type="button" data-pay-review-refresh onClick={() => load()} className="text-xs font-bold text-brand-accent hover:text-brand-ink">Revisar otra vez</button>
              </div>
            )}

            {link.status === 'paid' && (
              <div className="text-center space-y-2" data-pay-done>
                <span className="w-14 h-14 mx-auto rounded-full bg-emerald-50 text-emerald-600 flex items-center justify-center"><CheckCircle2 size={28} /></span>
                <h1 className="text-lg font-black text-brand-ink">{isDeposit ? '¡Pagaste tu adelanto!' : '¡Pago recibido!'}</h1>
                <p className="text-sm text-slate-600">
                  {isDeposit
                    ? `Tu cita${link.appointment ? ` ${link.appointment}` : ''} quedó reservada y confirmada. El resto se paga en la sede.`
                    : link.online_gift
                      ? 'Tu gift card está lista. En tu portal puedes ver cuándo se envía.'
                    : link.online_package
                      ? 'Tu paquete ya está a tu nombre. Reserva tus sesiones desde tu portal.'
                      : `${link.company.name} ya recibió tu pago${link.paid_at ? ` (${momentOf(link.paid_at)})` : ''}.`}
                </p>
              </div>
            )}

            {['expired', 'cancelled', 'failed'].includes(link.status) && (
              <div className="text-center space-y-2" data-pay-closed>
                <span className="w-14 h-14 mx-auto rounded-full bg-slate-100 text-slate-600 flex items-center justify-center"><XCircle size={28} /></span>
                <h1 className="text-lg font-black text-brand-ink">{link.status === 'expired' ? 'Este link venció' : 'Este link ya no está disponible'}</h1>
                <p className="text-sm text-slate-600">
                  {link.reason ?? (link.status === 'expired'
                    ? isDeposit ? 'Pasó el tiempo para pagar el adelanto. Si el horario sigue libre, vuelve a reservarlo.' : link.online_package ? 'Pasó el tiempo para pagar. Si aún lo quieres, cómpralo otra vez desde tu portal.' : 'Pídele a la empresa un link nuevo.'
                    : 'Pídele a la empresa un link nuevo.')}
                </p>
                <p className="text-xs text-slate-500">No se te cobró nada.</p>
              </div>
            )}

            {error && <p role="alert" className="text-sm text-red-600 bg-red-50 border border-red-100 rounded-xl px-4 py-3">{error}</p>}

            {link.online_package && !['pending', 'confirming', 'review'].includes(link.status) && (
              <Link href="/portal" data-back-portal className="w-full flex items-center justify-center gap-2 px-5 py-3 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover transition-colors">
                <CalendarCheck size={16} /> Volver a mi portal
              </Link>
            )}

            {fromPortal && !link.online_package && !isDeposit && link.status !== 'pending' && (
              <Link href="/portal" data-back-portal className="w-full flex items-center justify-center gap-2 px-5 py-3 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover transition-colors">
                <CalendarCheck size={16} /> Volver a mi portal
              </Link>
            )}

            {isDeposit && !['pending', 'confirming', 'review'].includes(link.status) && (
              <Link href="/portal" data-back-portal className="w-full flex items-center justify-center gap-2 px-5 py-3 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover transition-colors">
                <CalendarCheck size={16} /> {link.status === 'paid' ? 'Ver mis citas' : 'Elegir otro horario'}
              </Link>
            )}
          </div>
        </section>

        <p className="flex items-center justify-center gap-1.5 text-xs text-slate-500">
          <ShieldCheck size={13} /> {link.simulated ? 'Simulación de pasarela' : onlyTransfer ? 'Pago con comprobante revisado por la empresa' : `Pago procesado por ${link.provider}`}
        </p>
      </div>
      {link.conversion && <TrackingConsent tracking={link.conversion.tracking} onChoose={setConsent} />}
    </div>
  );
}
