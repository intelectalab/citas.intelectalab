'use client';

import TaxRows from '@/features/sales/components/TaxRows';
import { money } from '@/features/sales/sales';
import type { Cart, CartPreview, PosBoard } from '../pos';

interface CartTotalsProps {
  cart: Cart;
  totals: CartPreview['totals'] | undefined;
  currency: PosBoard['currency'] | undefined;
  lineCount: number;
  lineSaving: number;
  membershipSaving: number;
  previewing: boolean;
}

export default function CartTotals({ cart, totals, currency, lineCount, lineSaving, membershipSaving, previewing }: CartTotalsProps) {
  return (
    <div className="space-y-1.5 text-sm border-t border-dashed border-slate-200 pt-4" data-cart-totals>
      <div className="flex justify-between text-slate-500"><span>{lineCount} {lineCount === 1 ? 'ítem' : 'ítems'}</span><span className="tabular-nums">{totals ? money(totals.subtotal, totals.currency) : '—'}</span></div>
      {lineSaving > 0 && (
        <div className="flex justify-between text-emerald-700" data-line-saving><span>Ya descontado por línea</span><span className="tabular-nums">{money(lineSaving, totals?.currency ?? currency)}</span></div>
      )}
      {membershipSaving > 0 && (
        <div className="flex justify-between text-emerald-700" data-membership-saving><span>Ya descontado por membresía</span><span className="tabular-nums">{money(membershipSaving, totals?.currency ?? currency)}</span></div>
      )}
      {totals && totals.discount - (totals.manual_discount ?? 0) > 0.001 && (
        <div className="flex justify-between text-emerald-700"><span>Cupón {cart.coupon}</span><span className="tabular-nums">− {money(totals.discount - (totals.manual_discount ?? 0), totals.currency)}</span></div>
      )}
      {totals && (totals.manual_discount ?? 0) > 0 && (
        <div className="flex justify-between text-emerald-700" data-manual-discount><span>Descuento a mano</span><span className="tabular-nums">− {money(totals.manual_discount ?? 0, totals.currency)}</span></div>
      )}
      {totals && (
        <>
          <TaxRows rowClass="flex justify-between text-slate-500" total={totals.total} tip={totals.tip ?? 0} tax={totals.tax} taxRate={totals.tax_rate} included={totals.prices_include_tax} detail={totals.tax_detail} currency={totals.currency} />
          {(totals.tip ?? 0) > 0 && (
            <div className="flex justify-between text-slate-500" data-cart-tip-total><span>Propina</span><span className="tabular-nums">{money(totals.tip ?? 0, totals.currency)}</span></div>
          )}
        </>
      )}
      <div className="flex items-center justify-between pt-2 border-t border-slate-200">
        <span className="font-bold text-brand-ink">Total</span>
        <span className="text-2xl font-black text-brand-ink tabular-nums" data-cart-total>{totals ? money(totals.total, totals.currency) : previewing ? 'Calculando...' : '—'}</span>
      </div>
    </div>
  );
}
