import Link from 'next/link';
import { Mail, MessageCircle } from 'lucide-react';
import { unitMoney } from '@/features/wallet/wallet';
import type { QuotePair } from '../campaigns';

const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;

export default function CostSummary({ quotes }: { quotes: QuotePair | null | undefined }) {
  const { whatsapp, email } = quotes ?? {};
  const breakeven = (n: number | null) => (n ? `Se paga con ${plural(n, 'cita', 'citas')}.` : '');

  if (!whatsapp && !email) return null;

  return (
    <div className="grid grid-cols-1 gap-3 md:grid-cols-2" data-cost-summary>
      {whatsapp && (
        <section className="space-y-1 rounded-2xl border border-slate-200 p-4" data-cost="whatsapp">
          <h3 className="flex items-center gap-2 text-sm font-bold text-slate-800"><MessageCircle size={16} className="text-brand-accent" /> Lo cobra Meta</h3>
          <p className="text-sm text-slate-600">{plural(whatsapp.count, 'mensaje', 'mensajes')} de WhatsApp a {unitMoney(whatsapp.unit_price, whatsapp.currency)}</p>
          <p className="text-lg font-extrabold text-brand-ink">Costo aproximado: {unitMoney(whatsapp.total, whatsapp.currency)}</p>
          <p className="text-xs text-slate-600">Meta lo cobra en la tarjeta que registraste. No sale de tu saldo.</p>
          <p className="text-xs font-semibold text-slate-600">{breakeven(whatsapp.breakeven_appointments)}</p>
        </section>
      )}
      {email && (
        <section className="space-y-1 rounded-2xl border border-slate-200 p-4" data-cost="email">
          <h3 className="flex items-center gap-2 text-sm font-bold text-slate-800"><Mail size={16} className="text-brand-accent" /> De tu saldo</h3>
          {email.billing === 'own' ? <p className="text-sm text-slate-600">Salen por el correo de tu empresa: no gastan tu saldo.</p> : (
            <>
              {email.included > 0 && <p className="text-sm text-slate-600">{plural(email.included, 'correo incluido', 'correos incluidos')} en tu plan (te quedan {email.included_left} este mes)</p>}
              {email.to_pay > 0 && <p className="text-sm text-slate-600">{plural(email.to_pay, 'correo', 'correos')} por pagar, a {unitMoney(email.unit_price, email.currency)}</p>}
              <p className="text-lg font-extrabold text-brand-ink">Total: {unitMoney(email.total, email.currency)}</p>
              {email.enough
                ? <p className="text-xs text-slate-600">Tienes {unitMoney(email.available, email.currency)}. Después del envío te quedan {unitMoney(email.after, email.currency)}.</p>
                : (
                  <div className="space-y-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900" data-wallet-short>
                    <p className="font-bold">Te faltan {unitMoney(email.missing, email.currency)}. Tu campaña queda guardada como borrador.</p>
                    <Link href="/wallet" className="font-bold underline underline-offset-2">Recargar saldo</Link>
                  </div>
                )}
              <p className="text-xs font-semibold text-slate-600">{breakeven(email.breakeven_appointments)}</p>
            </>
          )}
        </section>
      )}
    </div>
  );
}
