'use client';

import { Gift, Plus, Sparkles } from 'lucide-react';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { cleanAmount, money } from '@/features/sales/sales';
import type { Cart, PosBoard } from '../pos';
import { addButton } from './posParts';

type CustomForm = { description: string; price: string };
type GiftForm = { amount: string; name: string; email: string };

export function CustomLineForm({ cart, customForm, setCustomForm, customError, setCustomError, addCustom }: { cart: Cart; customForm: CustomForm; setCustomForm: (form: CustomForm) => void; customError: string; setCustomError: (error: string) => void; addCustom: () => void }) {
  return (
      <form
        className="rounded-2xl border border-slate-200/80 bg-white p-4 space-y-4 max-w-xl"
        data-custom-line-form
        onSubmit={(e) => { e.preventDefault(); addCustom(); }}
      >
        <div>
          <span className="flex items-center gap-1.5 text-sm font-bold text-brand-ink"><Sparkles size={15} className="text-brand-accent" /> Cobrar algo que no está en el catálogo</span>
          <p className="text-xs text-slate-500 mt-1">Por ejemplo, un arreglo extra o un recargo. Va en la venta y en el comprobante con el nombre que escribas.</p>
        </div>
        <div className="grid grid-cols-1 sm:grid-cols-[minmax(0,1fr)_9rem] gap-3">
          <div>
            <label className={labelClass} htmlFor="custom-description">Qué se cobra *</label>
            <input id="custom-description" maxLength={120} className={inputClass} placeholder="Ej. Arreglo extra" value={customForm.description} onChange={(e) => { setCustomForm({ ...customForm, description: e.target.value }); setCustomError(''); }} />
          </div>
          <div>
            <label className={labelClass} htmlFor="custom-price">Precio *</label>
            <input id="custom-price" inputMode="decimal" className={`${inputClass} tabular-nums`} placeholder="0.00" value={customForm.price} onChange={(e) => { setCustomForm({ ...customForm, price: cleanAmount(e.target.value) }); setCustomError(''); }} />
          </div>
        </div>
        {customError && <p role="alert" className="text-sm text-red-600 bg-red-50 border border-red-100 rounded-lg px-3 py-2">{customError}</p>}
        <button type="submit" data-add-custom-line disabled={!!cart.editBlocked} className={addButton}>
          <Plus size={13} /> Agregar al carrito
        </button>
      </form>
  );
}

export function GiftCardForm({ board, cart, giftForm, setGiftForm, giftError, setGiftError, addGiftCard }: { board: PosBoard | null; cart: Cart; giftForm: GiftForm; setGiftForm: (form: GiftForm) => void; giftError: string; setGiftError: (error: string) => void; addGiftCard: () => void }) {
  return (
      <form
        className="rounded-2xl border border-slate-200/80 bg-white p-4 space-y-4 max-w-xl"
        data-gift-card-form
        onSubmit={(e) => { e.preventDefault(); addGiftCard(); }}
      >
        <div>
          <span className="flex items-center gap-1.5 text-sm font-bold text-brand-ink"><Gift size={15} className="text-brand-accent" /> Vender una gift card</span>
          <p className="text-xs text-slate-500 mt-1">Se cobra como cualquier venta, con su comprobante. El código se crea y se activa cuando la venta queda pagada.</p>
        </div>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label className={labelClass} htmlFor="gift-amount">Monto *</label>
            <input id="gift-amount" inputMode="decimal" className={inputClass} placeholder="Desde 10" value={giftForm.amount} onChange={(e) => { setGiftForm({ ...giftForm, amount: e.target.value.replace(/[^\d.]/g, '').slice(0, 9) }); setGiftError(''); }} />
            <div className="flex flex-wrap gap-1.5 mt-2" data-gift-quick>
              {[50, 100, 150, 200, 300].map((value) => (
                <button
                  key={value}
                  type="button"
                  onClick={() => { setGiftForm({ ...giftForm, amount: String(value) }); setGiftError(''); }}
                  className={`px-2.5 py-1 text-xs font-bold rounded-lg border transition-colors ${Number(giftForm.amount) === value ? 'border-brand bg-brand text-white' : 'border-slate-200 text-slate-700 hover:bg-slate-50'}`}
                >
                  {money(value, board?.currency)}
                </button>
              ))}
            </div>
          </div>
          <div>
            <label className={labelClass} htmlFor="gift-name">Para quién (opcional)</label>
            <input id="gift-name" maxLength={150} className={inputClass} placeholder="Nombre de quien la recibe" value={giftForm.name} onChange={(e) => setGiftForm({ ...giftForm, name: e.target.value })} />
          </div>
          <div className="sm:col-span-2">
            <label className={labelClass} htmlFor="gift-email">Correo de quien la recibe (opcional)</label>
            <input id="gift-email" maxLength={250} inputMode="email" className={inputClass} value={giftForm.email} onChange={(e) => { setGiftForm({ ...giftForm, email: e.target.value }); setGiftError(''); }} />
          </div>
        </div>
        {giftError && <p role="alert" className="text-sm text-red-600 bg-red-50 border border-red-100 rounded-lg px-3 py-2">{giftError}</p>}
        <button type="submit" data-add-gift-card disabled={!!cart.editBlocked} className={addButton}>
          <Plus size={13} /> Agregar al carrito
        </button>
      </form>
  );
}
