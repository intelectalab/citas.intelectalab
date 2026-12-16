'use client';

import type { Dispatch, SetStateAction } from 'react';
import { TicketPercent, X } from 'lucide-react';
import Select from '@/app/components/common/Select';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { useVocabulary } from '@/hooks/useVocabulary';
import type { Cart, CartPreview, PosBoard } from '../pos';

interface CartAdjustmentsProps {
  board: PosBoard | null;
  cart: Cart;
  setCart: Dispatch<SetStateAction<Cart>>;
  preview: CartPreview | null;
  professionals: PosBoard['professionals'];
  couponInput: string;
  setCouponInput: (value: string) => void;
  couponError: string;
  setCouponError: (value: string) => void;
  applyCoupon: () => void;
  limitError: string;
  approval: { token: string; name: string } | null;
  setApprovalOpen: (open: boolean) => void;
  commissionsOn: boolean;
}

export default function CartAdjustments({ board, cart, setCart, preview, professionals, couponInput, setCouponInput, couponError, setCouponError, applyCoupon, limitError, approval, setApprovalOpen, commissionsOn }: CartAdjustmentsProps) {
  const vocab = useVocabulary();

  return (
    <>
      {cart.items.length > 0 && !cart.editBlocked && (
        <div data-cart-coupon>
          <label className={labelClass} htmlFor="pos-coupon">Cupón</label>
          {cart.coupon ? (
            <div className="flex items-center justify-between gap-3 border border-emerald-200 bg-emerald-50/60 rounded-lg px-3.5 py-2.5">
              <span className="flex items-center gap-1.5 text-sm font-bold text-emerald-800"><TicketPercent size={15} /> {cart.coupon}{preview?.coupon ? ` · ${preview.coupon.benefit}` : ''}</span>
              <button type="button" data-coupon-remove onClick={() => setCart((current) => ({ ...current, coupon: '' }))} className="flex items-center gap-1 text-xs font-semibold text-slate-600 hover:text-red-600 transition-colors">
                <X size={13} /> Quitar
              </button>
            </div>
          ) : (
            <div className="flex items-center gap-2">
              <input
                id="pos-coupon"
                maxLength={40}
                placeholder={`Código que trae ${vocab.pick('client', 'el', 'la')} ${vocab.client.toLowerCase()}`}
                className={`${inputClass} uppercase placeholder:normal-case`}
                value={couponInput}
                onChange={(e) => { setCouponInput(e.target.value.toUpperCase().replace(/\s/g, '')); setCouponError(''); }}
                onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); applyCoupon(); } }}
              />
              <button type="button" data-coupon-apply disabled={!couponInput} onClick={applyCoupon} className="shrink-0 px-4 py-2.5 text-sm font-semibold border border-slate-200 rounded-lg text-slate-700 hover:bg-slate-50 transition-colors disabled:opacity-50">
                Aplicar
              </button>
            </div>
          )}
          {couponError && <p role="alert" data-coupon-error className="text-xs text-red-600 mt-1.5">{couponError}</p>}
        </div>
      )}

      {limitError && !approval && (
        <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-sm text-amber-900" data-discount-over>
          <span>El descuento pasa de tu tope.</span>
          <button type="button" data-ask-approval onClick={() => setApprovalOpen(true)} className="px-3 py-1.5 text-xs font-bold rounded-lg bg-brand text-white hover:bg-brand-hover">Pedir autorización</button>
        </div>
      )}
      {approval && (
        <p className="text-xs text-emerald-800 bg-emerald-50 border border-emerald-200 rounded-lg px-3 py-2" data-discount-approved>Descuento autorizado por {approval.name}.</p>
      )}

      {cart.items.length > 0 && !cart.editBlocked && board?.discounts && (board.discounts.can_exceed || board.discounts.max_discount > 0 || board.discounts.ready) && (
        <div data-cart-discount>
          <label className={labelClass} htmlFor="pos-discount">Descuento a mano</label>
          {!board.discounts.ready ? (
            <p className="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">Falta actualizar la base de datos para dar descuentos a mano (php artisan migrate).</p>
          ) : (
            <div className="grid grid-cols-[8rem_1fr] gap-2">
              <input
                id="pos-discount"
                type="number"
                min={0}
                step="0.01"
                inputMode="decimal"
                placeholder="0.00"
                className={`${inputClass} tabular-nums`}
                value={cart.discount}
                onChange={(e) => setCart((current) => ({ ...current, discount: e.target.value }))}
              />
              <input
                maxLength={255}
                placeholder={`Motivo, por ejemplo: ${vocab.client.toLowerCase()} frecuente`}
                className={inputClass}
                value={cart.discountReason}
                onChange={(e) => setCart((current) => ({ ...current, discountReason: e.target.value }))}
              />
            </div>
          )}
          {board.discounts.ready && !board.discounts.can_exceed && (
            <p className="text-xs text-slate-500 mt-1.5" data-discount-limit>{board.discounts.max_discount > 0 ? `Puedes descontar hasta el ${board.discounts.max_discount} % de la venta, sumando los descuentos por línea.` : 'Tu empresa no permite descuentos sin autorización.'} Para más, quien tiene el permiso «Descuento alto» lo autoriza con su clave.</p>
          )}
        </div>
      )}

      {cart.items.length > 0 && !cart.editBlocked && board?.discounts?.tips_enabled && (
        <div data-cart-tip>
          <label className={labelClass} htmlFor="pos-tip">Propina</label>
          <input
            id="pos-tip"
            type="number"
            min={0}
            step="0.01"
            inputMode="decimal"
            placeholder="0.00"
            className={`${inputClass} tabular-nums`}
            value={cart.tip}
            onChange={(e) => setCart((current) => ({ ...current, tip: e.target.value }))}
          />
          <p className="text-xs text-slate-500 mt-1.5">Se suma al total que paga {vocab.pick('client', 'el', 'la')} {vocab.client.toLowerCase()}. No lleva IGV ni va en la boleta.</p>
          {Number(cart.tip || 0) > 0 && professionals.length > 0 && (
            <div className="mt-3" data-tip-professional>
              <Select
                label="Para quién es la propina"
                placeholder={preview?.tip_professional?.name ? `${preview.tip_professional.name} (quien atendió)` : 'Para el negocio'}
                value={cart.tipProfessional}
                onChange={(e) => setCart((current) => ({ ...current, tipProfessional: String(e.target.value) }))}
                options={professionals.map((p) => ({ value: p.id, label: p.display_name }))}
              />
              {commissionsOn && <p className="text-xs text-slate-500 mt-1.5" data-tip-commission>Le llega completa en sus comisiones del mes.</p>}
            </div>
          )}
        </div>
      )}
    </>
  );
}
