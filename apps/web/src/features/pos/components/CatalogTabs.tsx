'use client';

import Link from 'next/link';
import { BadgeCheck, Boxes, CalendarClock, Package, Plus, Receipt, Sparkles } from 'lucide-react';
import { Pager, type usePaged } from '@/app/components/common/Pager';
import { CustomerLink, ProfessionalLink } from '@/app/components/common/PersonLink';
import { money, momentOf } from '@/features/sales/sales';
import { whenOf, type Cart, type CartItem, type PendingAppointment, type PendingSale, type PosBoard } from '../pos';
import { addButton, tileClass, type PendingEntry } from './posParts';

type Paged<T> = ReturnType<typeof usePaged<T>>;
type Board = PosBoard | null;
type Can = PosBoard['can'] | undefined;
type Currency = PosBoard['currency'] | undefined;

export function PendingTab({ pendingEntries, pendingPage, term, inCart, cart, openSale, addAppointment }: { pendingEntries: PendingEntry[]; pendingPage: Paged<PendingEntry>; term: string; inCart: Set<string>; cart: Cart; openSale: (sale: PendingSale) => void; addAppointment: (appointment: PendingAppointment) => void }) {
  return (
      <>
        {pendingEntries.length === 0 ? (
          <p className="text-sm text-slate-500 py-6 text-center">
            {term ? 'Nada coincide con lo que buscas.' : 'No hay nada por cobrar en esta sede: ni citas de hoy sin pagar, ni atendidas sin cobrar, ni ventas pendientes.'}
          </p>
        ) : (
          <div className="grid grid-cols-1 md:grid-cols-2 gap-3" data-pending>
            {pendingPage.rows.map((entry) => entry.kind === 'sale' ? (
              <article key={entry.sale.id} className={`${tileClass} border-amber-200 bg-amber-50/40`} data-pending-sale={entry.sale.code}>
                <div className="flex items-start justify-between gap-2">
                  <span className="flex items-center gap-1.5 text-sm font-bold text-brand-ink"><Receipt size={15} /> Venta {entry.sale.code}</span>
                  <span className="px-2 py-0.5 text-xs rounded-full font-semibold bg-amber-100 text-amber-800">{(entry.sale.deposit ?? 0) > 0 ? 'Adelanto pagado' : entry.sale.status === 'partial' ? 'Pago parcial' : 'Por cobrar'}</span>
                </div>
                <span className="text-sm font-semibold text-slate-800">
                  {entry.sale.customer ? <CustomerLink id={entry.sale.customer.id}>{entry.sale.customer.name}</CustomerLink> : 'Sin cliente'}
                </span>
                <span className="text-xs text-slate-500 line-clamp-2">{entry.sale.detail}</span>
                {(entry.sale.deposit ?? 0) > 0 && <span className="text-xs font-semibold text-brand-accent">Adelanto en línea {money(entry.sale.deposit, entry.sale.currency)} · falta {money(entry.sale.balance, entry.sale.currency)}</span>}
                <span className="text-xs text-slate-500">{momentOf(entry.sale.created_at)}{entry.sale.by ? ` · ${entry.sale.by}` : ''}</span>
                <div className="flex items-center justify-between gap-2 mt-auto">
                  <span className="text-sm font-black text-brand-ink tabular-nums">{money(entry.sale.balance, entry.sale.currency)}</span>
                  <button type="button" data-open-sale={entry.sale.code} onClick={() => openSale(entry.sale)} className={addButton.replace('mt-auto self-start ', '')}>
                    Abrir
                  </button>
                </div>
              </article>
            ) : (
              <article key={entry.appointment.id} className={tileClass} data-pending-appointment={entry.appointment.code}>
                <div className="flex items-start justify-between gap-2">
                  <span className="text-sm font-bold text-brand-ink">{whenOf(entry.appointment.starts_at, entry.appointment.today)}</span>
                  <span className="px-2 py-0.5 text-xs rounded-full font-semibold bg-slate-100 text-slate-600">{entry.appointment.status_name}</span>
                </div>
                <span className="text-sm font-semibold text-slate-800">
                  {entry.appointment.customer ? <CustomerLink id={entry.appointment.customer.id}>{entry.appointment.customer.name}</CustomerLink> : 'Sin cliente'}
                </span>
                <span className="text-xs text-slate-500">
                  {entry.appointment.service} · {entry.appointment.professional ? <ProfessionalLink id={entry.appointment.professional.id}>{entry.appointment.professional.name}</ProfessionalLink> : '—'} · {entry.appointment.code}
                </span>
                <div className="flex items-center justify-between gap-2 mt-auto">
                  <span className="text-sm font-black text-brand-ink tabular-nums">{money(entry.appointment.price, entry.appointment.currency)}</span>
                  <button
                    type="button"
                    data-add-appointment={entry.appointment.code}
                    disabled={inCart.has(entry.appointment.id) || !!cart.editBlocked}
                    onClick={() => addAppointment(entry.appointment)}
                    className={addButton.replace('mt-auto self-start ', '')}
                  >
                    {inCart.has(entry.appointment.id) ? 'En el carrito' : <><Plus size={13} /> Agregar</>}
                  </button>
                </div>
              </article>
            ))}
          </div>
        )}
        {pendingPage.pages > 1 && <Pager page={pendingPage.page} pages={pendingPage.pages} onChange={pendingPage.setPage} />}
      </>
  );
}

export function ServicesTab({ board, can, services, servicePage, term, currency, cart, addItem, setWalkInOpen }: { board: Board; can: Can; services: PosBoard['services']; servicePage: Paged<PosBoard['services'][number]>; term: string; currency: Currency; cart: Cart; addItem: (item: CartItem) => void; setWalkInOpen: (open: boolean) => void }) {
  return (
      <>
        <p className="flex items-start gap-2 text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2" data-services-hint>
          <Sparkles size={14} className="shrink-0 mt-0.5" />
          <span>
            Lo que vendes aquí no ocupa la agenda. Si alguien va a atender a la persona{board?.services?.[0] ? ` (por ejemplo, ${board.services[0].name.toLowerCase()} para quien llegó sin reserva)` : ' que llegó sin reserva'},
            {can?.walk_in
              ? <> usa <button type="button" onClick={() => setWalkInOpen(true)} className="font-bold underline underline-offset-2">Agendar para ahora</button> para que quede en la agenda y en los tiempos de atención.</>
              : ' pide a recepción que lo agende para ahora: así queda en la agenda y luego lo cobras desde "Por cobrar".'}
          </span>
        </p>
        {services.length === 0 ? (
          <p className="text-sm text-slate-500 py-6 text-center">{term ? 'Ningún servicio coincide.' : 'Tu empresa aún no tiene servicios activos.'}</p>
        ) : (
          <div className="grid grid-cols-1 md:grid-cols-2 gap-3" data-services>
            {servicePage.rows.map((service) => (
              <article key={service.id} className={tileClass} data-service={service.name}>
                <span className="text-sm font-bold text-brand-ink">{service.name}</span>
                <span className="text-xs text-slate-500">{[service.category, `${service.duration_minutes} min`].filter(Boolean).join(' · ')}</span>
                <div className="flex items-center justify-between gap-2 mt-auto">
                  <span className="text-sm font-black text-brand-ink tabular-nums">{money(service.price, currency)}</span>
                  <button
                    type="button"
                    data-add-service={service.name}
                    disabled={!!cart.editBlocked}
                    onClick={() => addItem({ type: 'service', id: service.id, quantity: 1, professional_id: null, label: service.name, unit_price: service.price })}
                    className={addButton.replace('mt-auto self-start ', '')}
                  >
                    <Plus size={13} /> Agregar
                  </button>
                </div>
              </article>
            ))}
          </div>
        )}
        {servicePage.pages > 1 && <Pager page={servicePage.page} pages={servicePage.pages} onChange={servicePage.setPage} />}
      </>
  );
}

export function ProductsTab({ board, can, products, productPage, term, currency, cart, addItem }: { board: Board; can: Can; products: PosBoard['products']; productPage: Paged<PosBoard['products'][number]>; term: string; currency: Currency; cart: Cart; addItem: (item: CartItem) => void }) {
  return (
      <>
        {products.length === 0 ? (
          <p className="text-sm text-slate-500 py-6 text-center">
            {term ? 'Ningún producto coincide.' : 'Aún no tienes productos para vender.'}
            {!term && can?.products && <> <Link href="/products" className="font-semibold text-brand-accent underline underline-offset-2">Regístralos en Productos</Link>.</>}
          </p>
        ) : (
          <div className="grid grid-cols-1 md:grid-cols-2 gap-3" data-products>
            {productPage.rows.map((product) => {
              const showStock = Boolean(board?.inventory_enabled && product.track_stock && product.stock !== null && product.stock !== undefined);
              const stockVal = product.stock ?? 0;
              const inCartQty = cart.items.filter((i) => i.type === 'product' && i.id === product.id).reduce((s, i) => s + i.quantity, 0);
              const noMoreStock = showStock && !board?.allow_negative_stock && stockVal - inCartQty <= 0;

              return (
                <article key={product.id} className={tileClass} data-product={product.name}>
                  <div className="flex items-start justify-between gap-2">
                    <span className="flex items-center gap-1.5 text-sm font-bold text-brand-ink"><Package size={14} className="text-brand-accent shrink-0" /> {product.name}</span>
                    {showStock && (
                      <span className={`shrink-0 px-2 py-0.5 text-[11px] font-bold rounded-full ${stockVal <= 0 ? 'bg-red-50 text-red-600' : stockVal <= 3 ? 'bg-amber-50 text-amber-700' : 'bg-slate-100 text-slate-600'}`}>
                        {stockVal <= 0 ? 'Sin stock' : `${stockVal} disp.`}
                      </span>
                    )}
                  </div>
                  <span className="text-xs text-slate-500">{[product.category, product.sku].filter(Boolean).join(' · ')}</span>
                  <div className="flex items-center justify-between gap-2 mt-auto">
                    <span className="text-sm font-black text-brand-ink tabular-nums">{money(product.price, currency)}</span>
                    <button
                      type="button"
                      data-add-product={product.name}
                      disabled={!!cart.editBlocked || noMoreStock}
                      onClick={() => addItem({ type: 'product', id: product.id, quantity: 1, label: product.name, unit_price: product.price })}
                      className={addButton.replace('mt-auto self-start ', '')}
                    >
                      <Plus size={13} /> {noMoreStock ? 'Agotado' : 'Agregar'}
                    </button>
                  </div>
                </article>
              );
            })}
          </div>
        )}
        {productPage.pages > 1 && <Pager page={productPage.page} pages={productPage.pages} onChange={productPage.setPage} />}
      </>
  );
}

export function PackagesTab({ can, plans, planPage, term, cart, addPackage }: { can: Can; plans: NonNullable<PosBoard['packages']>; planPage: Paged<NonNullable<PosBoard['packages']>[number]>; term: string; cart: Cart; addPackage: (planId: string) => void }) {
  return (
      <>
        {plans.length === 0 ? (
          <p className="text-sm text-slate-500 py-6 text-center">
            {term ? 'Ningún paquete coincide.' : 'Aún no tienes paquetes a la venta.'}
            {!term && can?.packages && <> <Link href="/packages" className="font-semibold text-brand-accent underline underline-offset-2">Créalos en Paquetes → Catálogo</Link>.</>}
          </p>
        ) : (
          <div className="grid grid-cols-1 md:grid-cols-2 gap-3" data-packages-catalog>
            {planPage.rows.map((plan) => (
              <article key={plan.id} className={tileClass} data-plan={plan.name}>
                <span className="flex items-center gap-1.5 text-sm font-bold text-brand-ink"><Boxes size={14} className="text-brand-accent shrink-0" /> {plan.name}</span>
                <span className="text-xs text-slate-500">{plan.items.map((i) => `${i.sessions} × ${i.name}`).join(' · ')}</span>
                <span className="flex items-center gap-1 text-xs text-slate-500">
                  {plan.booking_mode === 'scheduled' && <CalendarClock size={12} className="text-brand-accent" />}
                  {plan.schedule_label} · vale {plan.validity_days} {plan.validity_days === 1 ? 'día' : 'días'}
                </span>
                <div className="flex items-center justify-between gap-2 mt-auto">
                  <span>
                    <span className="block text-sm font-black text-brand-ink tabular-nums">{money(plan.price, plan.currency)}</span>
                    {plan.savings > 0 && <span className="block text-[11px] font-semibold text-emerald-700">Ahorra {money(plan.savings, plan.currency)}</span>}
                  </span>
                  <button type="button" data-add-plan={plan.name} disabled={!!cart.editBlocked} onClick={() => addPackage(plan.id)} className={addButton.replace('mt-auto self-start ', '')}>
                    <Plus size={13} /> Agregar
                  </button>
                </div>
              </article>
            ))}
          </div>
        )}
        {planPage.pages > 1 && <Pager page={planPage.page} pages={planPage.pages} onChange={planPage.setPage} />}
      </>
  );
}

export function MembershipsTab({ membershipPlans, membershipPage, term, cart, addMembership }: { membershipPlans: NonNullable<PosBoard['memberships']>; membershipPage: Paged<NonNullable<PosBoard['memberships']>[number]>; term: string; cart: Cart; addMembership: (planId: string) => void }) {
  return (
      <>
        {membershipPlans.length === 0 ? (
          <p className="text-sm text-slate-500 py-6 text-center">
            {term ? 'Ninguna membresía coincide.' : 'Aún no tienes planes de membresía a la venta.'}
            {!term && <> <Link href="/memberships" className="font-semibold text-brand-accent underline underline-offset-2">Créalos en Membresías → Planes</Link>.</>}
          </p>
        ) : (
          <div className="grid grid-cols-1 md:grid-cols-2 gap-3" data-memberships-catalog>
            {membershipPage.rows.map((plan) => (
              <article key={plan.id} className={tileClass} data-membership-plan={plan.name}>
                <span className="flex items-center gap-1.5 text-sm font-bold text-brand-ink"><BadgeCheck size={14} className="text-brand-accent shrink-0" /> {plan.name}</span>
                <span className="text-xs text-slate-500">{plan.benefits_text}</span>
                <div className="flex items-center justify-between gap-2 mt-auto">
                  <span className="block text-sm font-black text-brand-ink tabular-nums">{money(plan.price, plan.currency)} <span className="text-xs font-semibold text-slate-500">{plan.per_label}</span></span>
                  <button type="button" data-add-membership={plan.name} disabled={!!cart.editBlocked} onClick={() => addMembership(plan.id)} className={addButton.replace('mt-auto self-start ', '')}>
                    <Plus size={13} /> Agregar
                  </button>
                </div>
              </article>
            ))}
          </div>
        )}
        {membershipPage.pages > 1 && <Pager page={membershipPage.page} pages={membershipPage.pages} onChange={membershipPage.setPage} />}
      </>
  );
}
