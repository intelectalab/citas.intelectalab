'use client';

import { BadgeCheck, CalendarClock, Minus, Plus, Trash2 } from 'lucide-react';
import Select from '@/app/components/common/Select';
import { ProfessionalLink } from '@/app/components/common/PersonLink';
import { sessionsLabel, type ScheduleDetails } from '@/features/packages/packages';
import { cleanAmount, money } from '@/features/sales/sales';
import type { Cart, CartItem, CartPreview, PosBoard, PreviewLine } from '../pos';
import { LINE_DISCOUNT_TYPES, PRICED_TYPES, stepButton } from './posParts';

interface CartLineProps {
  item: CartItem;
  index: number;
  line: PreviewLine | null;
  board: PosBoard | null;
  can: PosBoard['can'] | undefined;
  currency: PosBoard['currency'] | undefined;
  preview: CartPreview | null;
  cart: Cart;
  professionals: PosBoard['professionals'];
  commissionsOn: boolean;
  discountsOn: boolean;
  changeItem: (index: number, changes: Partial<CartItem>) => void;
  removeItem: (index: number) => void;
  setScheduleInitial: (details: ScheduleDetails | null) => void;
  setScheduleIndex: (index: number | null) => void;
}

export default function CartLine({ item, index, line, board, can, currency, preview, cart, professionals, commissionsOn, discountsOn, changeItem, removeItem, setScheduleInitial, setScheduleIndex }: CartLineProps) {
  return (
    <div className="rounded-xl border border-slate-200 px-3.5 py-3 space-y-2" data-cart-line={line?.description ?? item.label}>
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <span className="block text-sm font-semibold text-slate-800">{line?.description ?? item.label}</span>
          <span className="block text-xs text-slate-500">
            {item.type === 'appointment'
              ? <>Cita {line?.appointment?.code ?? ''}{line?.appointment ? ` · ${line.appointment.starts_at.slice(11)}` : ''}{line?.professional ? <> · <ProfessionalLink id={line.professional.id}>{line.professional.name}</ProfessionalLink></> : ''}</>
              : item.type === 'membership'
                ? `Membresía${line?.membership_plan ? ` · ${line.membership_plan.period_label} · ${line.membership_plan.benefits_text}` : ''}${line?.membership_plan?.replaces ? `. Reemplaza a ${line.membership_plan.replaces.code} (${line.membership_plan.replaces.name}), que deja de valer desde hoy${line.membership_plan.replaces.credit > 0 ? `. Se descuenta ${money(line.membership_plan.replaces.credit, board?.currency)} de lo que le quedaba pagado` : ''}` : ''}`
              : item.type === 'gift_card'
                ? `Gift card · se activa al pagar${item.gift?.recipient_email ? ` · ${item.gift.recipient_email}` : ''}`
              : item.type === 'package'
                ? (() => {
                  const plan = (board?.packages ?? []).find((p) => p.id === item.id);
                  const sessions = line?.package?.sessions ?? plan?.sessions;
                  const label = line?.package?.schedule_label ?? plan?.schedule_label;
                  return `Paquete${sessions ? ` · ${sessionsLabel(sessions)}` : ''}${label ? ` · ${label}` : ''}`;
                })()
                : item.type === 'custom'
                  ? `Fuera del catálogo · ${money(line?.unit_price ?? item.unit_price, currency)} c/u`
                : `${item.type === 'service' ? 'Servicio' : 'Producto'} · ${money(line?.unit_price ?? item.unit_price, currency)} c/u`}
            {line?.list_price != null && <span className="block text-amber-800" data-price-changed>Precio cambiado a mano · antes {money(line.list_price, currency)}</span>}
          </span>
        </div>
        <div className="text-right shrink-0">
          {(line?.discount ?? 0) > 0 && <span className="block text-xs text-slate-500 line-through tabular-nums">{money((line?.total ?? 0) + (line?.discount ?? 0), currency)}</span>}
          <span className="block text-sm font-bold text-slate-800 tabular-nums">{money(line?.total ?? item.unit_price * item.quantity, currency)}</span>
        </div>
      </div>

      {preview?.membership && (item.type === 'service' || item.type === 'appointment' || (item.type === 'product' && preview.membership.discount_scope === 'all')) && !cart.editBlocked && (line?.membership || item.no_membership) && (
        <div className={`flex items-center justify-between gap-2 rounded-lg px-2.5 py-2 text-xs ${item.no_membership ? 'bg-slate-50 text-slate-600' : 'bg-emerald-50 text-emerald-800'}`} data-line-membership>
          <span className="flex items-center gap-1.5 font-semibold"><BadgeCheck size={13} /> {item.no_membership ? 'Se cobra sin la membresía' : line?.membership?.label}</span>
          <button type="button" data-toggle-membership onClick={() => changeItem(index, { no_membership: !item.no_membership })} className="font-bold underline underline-offset-2">
            {item.no_membership ? 'Aplicar membresía' : 'Cobrar sin membresía'}
          </button>
        </div>
      )}

      {item.type === 'package' && (board?.packages ?? []).find((p) => p.id === item.id)?.booking_mode === 'scheduled' && (
        <div className={`flex items-center justify-between gap-2 rounded-lg px-2.5 py-2 text-xs ${item.details?.slots.length ? 'bg-brand-soft/15 text-brand-ink' : 'bg-amber-50 text-amber-800'}`} data-package-schedule>
          <span className="flex items-center gap-1.5 font-semibold">
            <CalendarClock size={13} />
            {item.details?.slots.length ? `${item.details.slots.length} de ${(board?.packages ?? []).find((p) => p.id === item.id)?.sessions ?? item.details.slots.length} con fecha` : 'Sin fechas todavía'}
          </span>
          {!cart.editBlocked && (
            <button type="button" data-schedule-line disabled={!cart.customer} title={cart.customer ? undefined : 'Elige primero al cliente'} onClick={() => { setScheduleInitial(item.details ?? null); setScheduleIndex(index); }}
              className="font-bold underline underline-offset-2 disabled:opacity-50 disabled:no-underline">
              {item.details?.slots.length ? 'Cambiar fechas' : 'Agendar sesiones'}
            </button>
          )}
        </div>
      )}

      <div className="flex flex-wrap items-center gap-2">
        {item.type !== 'appointment' && item.type !== 'package' && item.type !== 'membership' && item.type !== 'gift_card' && (
          <div className="flex items-center gap-1.5" data-quantity>
            <button type="button" aria-label="Uno menos" data-qty-minus disabled={item.quantity <= 1 || !!cart.editBlocked} onClick={() => changeItem(index, { quantity: item.quantity - 1 })} className={stepButton}><Minus size={13} /></button>
            <span className="w-7 text-center text-sm font-semibold tabular-nums" data-qty>{item.quantity}</span>
            <button type="button" aria-label="Uno más" data-qty-plus disabled={item.quantity >= (item.type === 'service' ? 99 : 999) || !!cart.editBlocked} onClick={() => changeItem(index, { quantity: item.quantity + 1 })} className={stepButton}><Plus size={13} /></button>
          </div>
        )}
        {can?.price && PRICED_TYPES.includes(item.type) && (!cart.editBlocked || item.price != null) && (
          <label className="flex items-center gap-1 rounded-lg border border-slate-200 px-2 py-1 text-xs text-slate-600" data-line-price>
            <span>Precio</span>
            <input
              inputMode="decimal"
              aria-label="Precio de la línea"
              placeholder={String(line?.list_price ?? line?.unit_price ?? '')}
              disabled={!!cart.editBlocked}
              className="w-16 bg-transparent text-right font-semibold tabular-nums outline-none"
              value={item.price != null ? String(item.price) : ''}
              onChange={(e) => {
                const raw = cleanAmount(e.target.value);
                changeItem(index, { price: raw === '' ? null : Number(raw) });
              }}
            />
          </label>
        )}
        {(item.type === 'service' || item.type === 'custom' || (item.type === 'product' && commissionsOn)) && professionals.length > 0 && (
          <div className="flex-1 min-w-[9rem]">
            <Select
              variant="chip"
              ariaLabel={item.type === 'product' ? 'Quién lo vendió' : 'Quién lo atendió'}
              placeholder={item.type === 'product' ? '¿Quién lo vendió? (opcional)' : '¿Quién atendió? (opcional)'}
              value={item.professional_id ?? ''}
              disabled={!!cart.editBlocked}
              onChange={(e) => changeItem(index, { professional_id: String(e.target.value) || null })}
              options={professionals.map((p) => ({ value: p.id, label: p.display_name }))}
            />
          </div>
        )}
        {discountsOn && LINE_DISCOUNT_TYPES.includes(item.type) && (!cart.editBlocked || (item.discount_percent ?? 0) > 0) && (
          <label className="flex items-center gap-1 rounded-lg border border-slate-200 px-2 py-1 text-xs text-slate-600" data-line-discount>
            <span>Desc.</span>
            <input
              inputMode="decimal"
              aria-label="Descuento de la línea en porcentaje"
              placeholder="0"
              disabled={!!cart.editBlocked}
              className="w-10 bg-transparent text-right font-semibold tabular-nums outline-none"
              value={item.discount_percent ? String(item.discount_percent) : ''}
              onChange={(e) => {
                const value = Math.min(100, Number(e.target.value.replace(/[^\d.]/g, '').slice(0, 5) || 0));
                changeItem(index, { discount_percent: value > 0 ? value : null });
              }}
            />
            <span>%</span>
          </label>
        )}
        {!cart.editBlocked && (
          <button type="button" title="Quitar del carrito" data-remove-line onClick={() => removeItem(index)} className="ml-auto p-1.5 text-slate-500 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors">
            <Trash2 size={15} />
          </button>
        )}
      </div>
    </div>
  );
}
