'use client';

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { Gift, Send } from 'lucide-react';
import Badge from '@/app/components/common/Badge';
import DateField from '@/app/components/common/DateField';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import OptionCard from '@/app/components/common/OptionCard';
import SectionTitle from '@/app/components/common/SectionTitle';
import { ErrorAlert } from '@/app/components/common/Alert';
import { PagedList } from '@/app/components/common/Pager';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { api } from '@/lib/axios';
import { cleanAmount, money } from '@/features/sales/sales';
import { portalError } from '../portal';
import type { PortalSchemas } from '@/types/panel';

export type PortalGifts = PortalSchemas['PortalGiftCards'];
type Bought = PortalSchemas['PortalBoughtGiftCard'];

const day = (iso: string) => new Date(iso).toLocaleDateString('es-PE', { day: 'numeric', month: 'long', year: 'numeric' });

const STATES: Record<Bought['state'], { label: string; tone: string }> = {
  scheduled: { label: 'Programada', tone: 'bg-amber-50 text-amber-800' },
  sending: { label: 'Enviando', tone: 'bg-amber-50 text-amber-800' },
  sent: { label: 'Enviada', tone: 'bg-emerald-50 text-emerald-700' },
  failed: { label: 'No se pudo enviar', tone: 'bg-rose-50 text-rose-700' },
  blocked: { label: 'En revisión', tone: 'bg-slate-100 text-slate-700' },
  cancelled: { label: 'Anulada', tone: 'bg-slate-100 text-slate-700' },
};

const stateText = (gift: Bought) => {
  if (gift.state === 'scheduled') return `Se envía el ${day(gift.deliver_at)} a ${gift.recipient_email}`;
  if (gift.state === 'failed') return `Revisa el correo: ${gift.recipient_email}`;
  if (gift.state === 'sent' && gift.delivered_at) return `Enviada el ${day(gift.delivered_at)} a ${gift.recipient_email}`;
  return gift.recipient_email ?? '';
};

export default function PortalGiftCards({ data, onChanged }: { data: PortalGifts; onChanged: (next: PortalGifts, text: string) => void }) {
  const router = useRouter();
  const offer = data.offer;
  const [open, setOpen] = useState(false);
  const [amount, setAmount] = useState('');
  const [free, setFree] = useState(false);
  const [sender, setSender] = useState(data.sender_name);
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [message, setMessage] = useState('');
  const [when, setWhen] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [fixing, setFixing] = useState<Bought | null>(null);

  const start = () => {
    setError('');
    setFree(!offer?.amounts.length);
    setAmount(offer?.amounts.length ? String(offer.amounts[0]) : '');
    setOpen(true);
  };

  const buy = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      setBusy(true);
      setError('');
      const res = await api.post<PortalSchemas['ShopPurchase']>('/portal/gift-cards', { amount: Number(amount), sender_name: sender.trim(), recipient_name: name.trim(), recipient_email: email.trim(), message: message.trim() || null, deliver_on: when || null });
      if (res.data.token) {
        router.push(`/pay/${res.data.token}`);
        return;
      }
      const next = await api.get<PortalGifts>('/portal/gift-cards');
      setOpen(false);
      setBusy(false);
      onChanged(next.data, 'Tu gift card ya está pagada.');
    } catch (err) {
      setError(portalError(err, 'No se pudo iniciar la compra.'));
      setBusy(false);
    }
  };

  const resend = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!fixing) return;
    try {
      setBusy(true);
      setError('');
      const res = await api.post<PortalGifts>(`/portal/gift-cards/${fixing.id}/resend`, { recipient_email: email.trim() });
      const waiting = fixing.state === 'scheduled';
      setFixing(null);
      onChanged(res.data, waiting ? 'Listo: guardamos el correo. Se enviará en la fecha que elegiste.' : 'Listo: la enviamos otra vez. El enlace anterior ya no sirve.');
    } catch (err) {
      setError(portalError(err, 'No se pudo enviar.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="space-y-4" data-card="portal-gifts">
      {offer && (
        <section className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-5 space-y-3">
          <SectionTitle><Gift size={16} className="text-brand-accent" /> Regalar una gift card</SectionTitle>
          <p className="text-sm text-slate-600">Elige el monto, escribe un mensaje y nosotros se la enviamos por correo el día que quieras.</p>
          <button type="button" onClick={start} data-action="gift-start" className="inline-flex items-center gap-2 px-5 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover"><Gift size={16} aria-hidden="true" /> Regalar</button>
        </section>
      )}

      {data.bought.length > 0 && (
        <section className="bg-white rounded-3xl border border-slate-200/80 shadow-xs overflow-hidden">
          <div className="px-5 pt-5 pb-3"><SectionTitle><Send size={16} className="text-brand-accent" /> Las que regalaste</SectionTitle></div>
          <div className="border-t border-slate-100">
            <PagedList items={data.bought} empty="Aún no regalaste ninguna." renderRow={(gift) => (
              <li key={gift.id} className="px-5 py-4 space-y-1.5" data-bought-gift={gift.state}>
                <div className="flex items-start justify-between gap-3">
                  <span className="min-w-0 text-sm font-bold text-slate-800 break-words">{money(gift.amount, offer?.currency)} para {gift.recipient_name}</span>
                  <Badge tone={STATES[gift.state].tone} bold nowrap>{STATES[gift.state].label}</Badge>
                </div>
                <p className="text-xs text-slate-600 break-words">{stateText(gift)}</p>
                {gift.can_resend && <button type="button" data-action="gift-fix" onClick={() => { setError(''); setEmail(gift.recipient_email ?? ''); setFixing(gift); }} className="text-xs font-bold text-brand-accent underline underline-offset-2">{gift.state === 'scheduled' ? 'Corregir el correo' : 'Corregir el correo o enviar otra vez'}</button>}
              </li>
            )} />
          </div>
        </section>
      )}

      {offer && (
        <FormDrawer isOpen={open} onClose={() => setOpen(false)} title="Regalar una gift card" subtitle="Le llega por correo a quien tú elijas" icon={<Gift size={18} />}>
          <form onSubmit={buy} className="space-y-4" data-gift-form>
            <div>
              <span className={labelClass} id="gift-amount-label">Monto</span>
              <div className="grid grid-cols-2 gap-2" role="radiogroup" aria-labelledby="gift-amount-label">
                {offer.amounts.map((value) => <OptionCard key={value} type="button" role="radio" aria-checked={!free && Number(amount) === value} selected={!free && Number(amount) === value} onClick={() => { setFree(false); setAmount(String(value)); }} className="rounded-xl border px-3.5 py-2.5 text-sm font-bold text-brand-ink">{money(value, offer.currency)}</OptionCard>)}
                {offer.free && offer.amounts.length > 0 && <OptionCard type="button" role="radio" aria-checked={free} selected={free} onClick={() => { setFree(true); setAmount(''); }} className="rounded-xl border px-3.5 py-2.5 text-sm font-bold text-brand-ink">Otro monto</OptionCard>}
              </div>
            </div>
            {free && <div><label className={labelClass} htmlFor="gift-free">¿Cuánto?</label><input id="gift-free" inputMode="decimal" required value={amount} onChange={(e) => setAmount(cleanAmount(e.target.value))} className={inputClass} aria-describedby="gift-free-help" /><p id="gift-free-help" className="text-xs text-slate-600 mt-1">Entre {money(offer.min, offer.currency)} y {money(offer.max, offer.currency)}.</p></div>}
            <div><label className={labelClass} htmlFor="gift-name">¿Para quién es?</label><input id="gift-name" required maxLength={80} value={name} onChange={(e) => setName(e.target.value)} className={inputClass} placeholder="Nombre" /></div>
            <div><label className={labelClass} htmlFor="gift-email">Su correo</label><input id="gift-email" type="email" required maxLength={250} value={email} onChange={(e) => setEmail(e.target.value)} className={inputClass} placeholder="correo@ejemplo.com" /></div>
            <div><label className={labelClass} htmlFor="gift-sender">De parte de</label><input id="gift-sender" required maxLength={80} value={sender} onChange={(e) => setSender(e.target.value)} className={inputClass} /></div>
            <div><label className={labelClass} htmlFor="gift-message">Mensaje (opcional)</label><textarea id="gift-message" rows={3} maxLength={200} value={message} onChange={(e) => setMessage(e.target.value)} className={inputClass} placeholder="Feliz cumpleaños…" /><p className="text-xs text-slate-600 mt-1 text-right tabular-nums">{message.length} de 200</p></div>
            <div><label className={labelClass} htmlFor="gift-when">¿Cuándo se la enviamos?</label><DateField id="gift-when" value={when} onChange={setWhen} min={offer.today} max={offer.last_day} placeholder="Apenas se pague" clearable /><p className="text-xs text-slate-600 mt-1">Si eliges otro día, sale a las 9 de la mañana.</p></div>
            <ul className="text-xs text-slate-600 bg-slate-50 border border-slate-200 rounded-xl px-4 py-3 space-y-1 list-disc pl-8" data-gift-terms>
              <li>{offer.validity_days > 0 ? `Vence ${offer.validity_days === 365 ? 'un año' : `${offer.validity_days} días`} después de enviarla.` : 'No vence.'}</li>
              <li>Se usa pagando en el local. No se cambia por dinero.</li>
              {offer.refund_days > 0 && <li>Si nadie la usó, puedes pedirnos la devolución de tu pago durante {offer.refund_days} {offer.refund_days === 1 ? 'día' : 'días'}. Usada, aunque sea en parte, no se devuelve.</li>}
              {offer.hold_hours > 0 && <li>Por seguridad, si es tu primera compra se puede usar {offer.hold_hours} {offer.hold_hours === 1 ? 'hora' : 'horas'} después.</li>}
            </ul>
            <ErrorAlert message={error} />
            <DrawerFooter look="modern" onCancel={() => setOpen(false)} saving={busy} savingLabel="Un momento…" disabled={!(Number(amount) > 0)} submitLabel={Number(amount) > 0 ? `Pagar ${money(Number(amount), offer.currency)}` : 'Pagar'} />
          </form>
        </FormDrawer>
      )}

      <FormDrawer isOpen={fixing !== null} onClose={() => setFixing(null)} title={`Gift card para ${fixing?.recipient_name ?? ''}`} subtitle={fixing?.state === 'scheduled' ? 'Corregir el correo' : 'Corregir el correo o enviar otra vez'} icon={<Send size={18} />}>
        <form onSubmit={resend} className="space-y-4">
          <div><label className={labelClass} htmlFor="gift-fix-email">Correo de quien la recibe</label><input id="gift-fix-email" type="email" required maxLength={250} value={email} onChange={(e) => setEmail(e.target.value)} className={inputClass} /></div>
          {fixing?.state !== 'scheduled' && <p className="text-xs text-slate-600">El enlace del correo anterior deja de servir. Si cambias el correo, también cambia el código.</p>}
          <ErrorAlert message={error} />
          <DrawerFooter look="modern" onCancel={() => setFixing(null)} saving={busy} savingLabel="Enviando…" submitLabel={fixing?.state === 'scheduled' ? 'Guardar' : 'Enviar'} />
        </form>
      </FormDrawer>
    </div>
  );
}
