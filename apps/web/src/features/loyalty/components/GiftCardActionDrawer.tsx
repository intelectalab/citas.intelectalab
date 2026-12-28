'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { Ban, CalendarPlus, CreditCard, Lock, LockOpen, Send } from 'lucide-react';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Button from '@/app/components/common/Button';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { cleanAmount, money } from '@/features/sales/sales';
import type { GiftCardAction, GiftCardRow, LoyaltyBoardData } from '../loyalty';

interface Props {
  giftCard: GiftCardRow | null;
  mode: GiftCardAction | null;
  currency: string;
  onClose: () => void;
  onSaved: (data: LoyaltyBoardData, notice: string) => void;
}

const MODES: Record<GiftCardAction, { title: string; submit: string; icon: React.ReactNode }> = {
  redeem: { title: 'Descontar saldo', submit: 'Descontar saldo', icon: <CreditCard size={20} /> },
  extend: { title: 'Ampliar vigencia', submit: 'Ampliar vigencia', icon: <CalendarPlus size={20} /> },
  cancel: { title: 'Anular', submit: 'Anular gift card', icon: <Ban size={20} /> },
  resend: { title: 'Reenviar', submit: 'Enviar', icon: <Send size={20} /> },
  block: { title: 'Bloquear', submit: 'Bloquear', icon: <Lock size={20} /> },
  unblock: { title: 'Desbloquear', submit: 'Desbloquear', icon: <LockOpen size={20} /> },
};

export default function GiftCardActionDrawer({ giftCard, mode, currency, onClose, onSaved }: Props) {
  const [amount, setAmount] = useState('');
  const [days, setDays] = useState('30');
  const [reason, setReason] = useState('');
  const [email, setEmail] = useState('');
  const view = mode ? MODES[mode] : null;
  const needsReason = mode !== null && mode !== 'redeem' && mode !== 'resend';
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!giftCard || !mode) return;
    setAmount(giftCard.balance.toFixed(2));
    setDays('30');
    setReason('');
    setEmail(giftCard.recipient_email ?? '');
    setError('');
  }, [giftCard, mode]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!giftCard || !mode) return;

    try {
      setSaving(true);
      setError('');
      if (mode === 'redeem') {
        const res = await api.post<LoyaltyBoardData>(`/loyalty/gift-cards/${giftCard.id}/redeem`, {
          amount: Number(amount || 0),
        });
        onSaved(res.data, `Se descontaron ${money(Number(amount || 0), currency)} de la gift card ${giftCard.code}.`);
      } else if (mode === 'cancel') {
        const res = await api.post<LoyaltyBoardData>(`/loyalty/gift-cards/${giftCard.id}/cancel`, { reason: reason.trim() });
        onSaved(res.data, `Gift card ${giftCard.code} anulada.`);
      } else if (mode === 'resend') {
        const res = await api.post<LoyaltyBoardData>(`/loyalty/gift-cards/${giftCard.id}/resend`, { recipient_email: email.trim() });
        onSaved(res.data, giftCard.delivery_state === 'scheduled' ? 'Guardamos el correo. Se enviará en su fecha.' : 'La gift card se envió otra vez. El enlace anterior ya no sirve.');
      } else if (mode === 'block' || mode === 'unblock') {
        const res = await api.post<LoyaltyBoardData>(`/loyalty/gift-cards/${giftCard.id}/block`, { blocked: mode === 'block', reason: reason.trim() });
        onSaved(res.data, mode === 'block' ? `Gift card ${giftCard.code} bloqueada: nadie puede usarla hasta que la desbloquees.` : `Gift card ${giftCard.code} desbloqueada.`);
      } else {
        const res = await api.post<LoyaltyBoardData>(`/loyalty/gift-cards/${giftCard.id}/extend`, {
          days: Number(days || 0),
          reason: reason.trim(),
        });
        onSaved(res.data, `Se amplió la vigencia de la gift card ${giftCard.code}.`);
      }
      onClose();
    } catch (err) {
      setError(apiError(err, 'No se pudo actualizar la gift card.'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <FormDrawer
      isOpen={Boolean(giftCard && mode)}
      onClose={onClose}
      title={`${view?.title ?? ''} · ${giftCard?.code ?? ''}`}
      subtitle={giftCard ? `Saldo disponible: ${money(giftCard.balance, currency)}` : undefined}
      icon={view?.icon}
    >
      {giftCard && (
        <form id="gc-action-form" onSubmit={handleSubmit} className="space-y-4">
          <ErrorAlert message={error} />

          <div className="rounded-xl bg-slate-50 border border-slate-200/80 p-3.5 space-y-1 text-xs text-slate-600">
            <div className="flex items-center justify-between">
              <span className="font-bold text-brand-ink font-mono">{giftCard.code}</span>
              <span className="font-bold text-emerald-700">Saldo: {money(giftCard.balance, currency)}</span>
            </div>
            {giftCard.recipient_name && <span className="block">Destinatario: {giftCard.recipient_name}</span>}
          </div>

          {mode === 'redeem' ? (
            <div>
              <label className={labelClass} htmlFor="gc-redeem-amount">Monto a descontar *</label>
              <input
                id="gc-redeem-amount"
                inputMode="decimal"
                required
                value={amount}
                onChange={(e) => setAmount(cleanAmount(e.target.value))}
                className={inputClass}
              />
              <p className="text-xs text-slate-500 mt-1.5">
                También puedes descontarla automáticamente al cobrar una cita o venta eligiendo &quot;Gift card&quot; como medio de pago.
              </p>
            </div>
          ) : mode === 'cancel' ? (
            <div className="space-y-2 text-sm text-slate-700">
              <p>Su saldo de {money(giftCard.balance, currency)} queda en cero y deja de aceptarse como medio de pago.</p>
              {giftCard.sale_id && <p className="bg-amber-50 border border-amber-200 text-amber-900 rounded-xl px-3.5 py-2.5">Anularla aquí no devuelve el dinero. Para devolverlo, hazlo desde la venta <Link href={`/sales?venta=${giftCard.sale_id}`} className="font-bold underline underline-offset-2">{giftCard.sale_code}</Link>: la gift card se anula sola.</p>}
            </div>
          ) : mode === 'resend' ? (
            <div>
              <label className={labelClass} htmlFor="gc-resend-email">Correo de quien la recibe *</label>
              <input id="gc-resend-email" type="email" required maxLength={250} value={email} onChange={(e) => setEmail(e.target.value)} className={inputClass} />
              <p className="text-xs text-slate-500 mt-1.5">El enlace anterior deja de servir. Si cambias el correo, también cambia el código.</p>
            </div>
          ) : mode === 'block' || mode === 'unblock' ? (
            <p className="text-sm text-slate-700">{mode === 'block' ? 'Úsalo si quien la compró reclamó el cobro a su banco o algo no cuadra. El saldo no se pierde.' : 'Volverá a aceptarse como medio de pago con el saldo que tenía.'}</p>
          ) : (
            <div>
              <label className={labelClass} htmlFor="gc-extend-days">Días adicionales de vigencia *</label>
              <input
                id="gc-extend-days"
                inputMode="numeric"
                required
                value={days}
                onChange={(e) => setDays(e.target.value.replace(/\D/g, '').slice(0, 4))}
                className={inputClass}
              />
            </div>
          )}

          {needsReason && (
            <div>
              <label className={labelClass} htmlFor="gc-action-reason">Motivo *</label>
              <input
                id="gc-action-reason"
                required
                maxLength={255}
                placeholder={mode === 'cancel' ? 'Ej. Se emitió por error' : mode === 'block' ? 'Ej. Reclamó el cobro a su banco' : mode === 'unblock' ? 'Ej. El banco resolvió el reclamo' : 'Ej. La clienta estuvo de viaje'}
                value={reason}
                onChange={(e) => setReason(e.target.value)}
                className={inputClass}
              />
            </div>
          )}

          <div className="flex items-center justify-end gap-3 pt-4 border-t border-slate-100">
            <Button type="button" variant="secondary" onClick={onClose}>
              Cancelar
            </Button>
            <Button type="submit" variant="primary" className={mode === 'cancel' ? '!bg-rose-600 hover:!bg-rose-700' : ''} disabled={saving || (needsReason && reason.trim().length < 3)}>
              {saving ? 'Guardando...' : view?.submit}
            </Button>
          </div>
        </form>
      )}
    </FormDrawer>
  );
}
