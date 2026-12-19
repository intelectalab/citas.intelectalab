'use client';

import { useRef, useState } from 'react';
import Link from 'next/link';
import { BadgeCheck, Boxes, FileText, Receipt, Sparkles, TicketPercent, Wallet } from 'lucide-react';
import Badge from '@/app/components/common/Badge';
import { PagedList } from '@/app/components/common/Pager';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { useVocabulary } from '@/hooks/useVocabulary';
import { api } from '@/lib/axios';
import type { VentasSchemas } from '@/types/panel';
import TaxRows from './TaxRows';
import { money, momentOf, SALE_BADGES, SUNAT_LABELS, type ChargeContext, type SalePayment } from '../sales';
import { chip, METHOD_ICONS, sectionTitle } from './chargeParts';

type Sale = NonNullable<ChargeContext['sale']>;

export function DocFields({ context, docType, setDocType, ruc, setRuc, businessName, setBusinessName, address, setAddress }: { context: ChargeContext; docType: string; setDocType: (value: string) => void; ruc: string; setRuc: (value: string) => void; businessName: string; setBusinessName: (value: string) => void; address: string; setAddress: (value: string) => void }) {
  const [found, setFound] = useState<VentasSchemas['RucLookup'] | null>(null);
  const asked = useRef('');
  const filled = useRef({ name: '', address: '' });

  const changeRuc = async (value: string) => {
    setRuc(value);
    setFound(null);
    asked.current = value;
    if (filled.current.name && businessName === filled.current.name) setBusinessName('');
    if (filled.current.address && address === filled.current.address) setAddress('');
    filled.current = { name: '', address: '' };
    if (value.length !== 11) return;

    try {
      const { data } = await api.get<VentasSchemas['RucLookup']>(`/ruc/${value}`);
      if (asked.current !== value) return;
      setFound(data);
      if (data.state !== 'found') return;
      if (data.name) setBusinessName(data.name);
      if (data.address) setAddress(data.address);
      filled.current = { name: data.name ?? '', address: data.address ?? '' };
    } catch {}
  };

  const blocked = found?.state === 'invalid' || found?.state === 'not_found';

  return (
  <div className="space-y-3" data-doc>
    <span className={labelClass}>Comprobante</span>
    <div className="flex flex-wrap gap-2" role="radiogroup" aria-label="Tipo de comprobante">
      {context.doc_types.map((type) => (
        <button key={type.value} type="button" role="radio" aria-checked={docType === type.value} data-doc-type={type.value} onClick={() => setDocType(type.value)} className={chip(docType === type.value)}>
          <FileText size={15} /> {type.label}
        </button>
      ))}
    </div>

    {docType === 'factura' ? (
      <div className="grid grid-cols-2 gap-3">
        <div>
          <label className={labelClass} htmlFor="charge-ruc">RUC *</label>
          <input id="charge-ruc" inputMode="numeric" maxLength={11} placeholder="20123456786" className={inputClass} value={ruc} aria-invalid={blocked} aria-describedby={found ? 'charge-ruc-note' : undefined} onChange={(e) => changeRuc(e.target.value.replace(/\D/g, ''))} />
        </div>
        <div>
          <label className={labelClass} htmlFor="charge-business">Razón social *</label>
          <input id="charge-business" maxLength={255} placeholder="Ej. Inversiones Lima SAC" className={inputClass} value={businessName} onChange={(e) => setBusinessName(e.target.value)} />
        </div>
        {found && (found.message || found.state === 'found') && (
          <p id="charge-ruc-note" role="status" data-ruc-state={found.state} className={`col-span-2 text-xs font-semibold ${blocked ? 'text-rose-700' : found.message ? 'text-amber-700' : 'text-emerald-700'}`}>
            {found.message ?? 'RUC activo en SUNAT.'}
          </p>
        )}
        <div className="col-span-2">
          <label className={labelClass} htmlFor="charge-address">Dirección fiscal</label>
          <input id="charge-address" maxLength={255} placeholder="Opcional" className={inputClass} value={address} onChange={(e) => setAddress(e.target.value)} />
        </div>
      </div>
    ) : (
      <p className="text-xs text-slate-500">
        {docType === 'boleta'
          ? (context.customer ? `A nombre de ${context.customer.name}${context.customer.document_number ? ` · documento ${context.customer.document_number}` : ' · sin documento registrado'}.` : 'Sin cliente: la boleta sale a nombre de «Cliente varios».')
          : 'Comprobante interno de tu empresa: no se envía a SUNAT.'}
      </p>
    )}
  </div>
  );
}

export function ChargeSummary({ context, sale, totals, appliedCoupon, isPaid, pointsInfo }: { context: ChargeContext; sale: Sale | null; totals: Sale | ChargeContext['preview']; appliedCoupon: Sale['coupon'] | ChargeContext['coupon'] | null; isPaid: boolean; pointsInfo: NonNullable<ChargeContext['loyalty']>['points'] | null }) {
  return (
    <section className="rounded-2xl border border-slate-200 overflow-hidden">
      <div className="flex items-center justify-between gap-3 px-5 py-3 bg-slate-50/80 border-b border-slate-100">
        <span className={sectionTitle}>Lo que se cobra</span>
        <Badge data-sale-status={sale?.status ?? 'none'} tone={SALE_BADGES[sale?.status ?? 'pending']} bold>
          {sale?.status_label ?? 'Por cobrar'}
        </Badge>
      </div>

      <div className="px-5 py-4 space-y-2 text-sm">
        {(sale?.items ?? [{ id: 'preview', description: context.item ?? 'Servicio', quantity: 1, total: context.preview.subtotal }]).map((item) => (
          <div key={item.id} className="flex items-start justify-between gap-3">
            <span className="font-semibold text-slate-800">{item.quantity > 1 ? `${item.quantity} × ` : ''}{item.description}</span>
            <span className="font-semibold text-slate-800 tabular-nums">{money(item.total, context?.sale?.currency ?? context?.preview.currency)}</span>
          </div>
        ))}

        {appliedCoupon && (
          <div className="flex items-start justify-between gap-3 text-emerald-700" data-coupon-line={appliedCoupon.code}>
            <span className="flex items-center gap-1.5 font-medium"><TicketPercent size={15} /> Cupón {appliedCoupon.code} ({appliedCoupon.benefit})</span>
            <span className="font-semibold tabular-nums">− {money(appliedCoupon.discount, context?.sale?.currency ?? context?.preview.currency)}</span>
          </div>
        )}

        {(sale?.manual_discount ?? 0) > 0 && (
          <div className="flex items-start justify-between gap-3 text-emerald-700" data-charge-manual-discount>
            <span className="font-medium">Descuento a mano{sale?.discount_reason ? ` (${sale.discount_reason})` : ''}</span>
            <span className="font-semibold tabular-nums">− {money(sale?.manual_discount ?? 0, context?.sale?.currency ?? context?.preview.currency)}</span>
          </div>
        )}
        <div className="pt-2 mt-2 border-t border-dashed border-slate-200 space-y-1 text-slate-500">
          <TaxRows total={totals.total} tip={sale?.tip ?? 0} tax={totals.tax} taxRate={totals.tax_rate} included={totals.prices_include_tax} detail={totals.tax_detail} currency={context?.sale?.currency ?? context?.preview.currency} />
          {(sale?.tip ?? 0) > 0 && <div className="flex justify-between" data-charge-tip><span>Propina</span><span className="tabular-nums">{money(sale?.tip ?? 0, context?.sale?.currency ?? context?.preview.currency)}</span></div>}
        </div>

        <div className="flex items-center justify-between pt-2 border-t border-slate-200">
          <span className="font-bold text-brand-ink">Total</span>
          <span className="text-xl font-black text-brand-ink tabular-nums" data-total>{money(totals.total, context?.sale?.currency ?? context?.preview.currency)}</span>
        </div>

        {sale && sale.paid > 0 && !isPaid && (
          <div className="flex items-center justify-between text-sm">
            <span className="text-slate-500">Pagado {money(sale.paid, context?.sale?.currency ?? context?.preview.currency)}</span>
            <span className="font-bold text-amber-700" data-balance>Saldo {money(sale.balance, context?.sale?.currency ?? context?.preview.currency)}</span>
          </div>
        )}

        {pointsInfo && pointsInfo.will_earn > 0 && !isPaid && (
          <div className="flex items-center justify-between pt-2 border-t border-slate-100 text-xs text-brand-accent">
            <span className="flex items-center gap-1.5 font-semibold"><Sparkles size={13} /> Puntos que sumará al completar el pago</span>
            <span className="font-bold">+{pointsInfo.will_earn} pts (disp. {pointsInfo.balance} pts)</span>
          </div>
        )}
      </div>
    </section>
  );
}

export function PackageNotes({ appointmentId, context, sale, canPay, saving, applyPackage }: { appointmentId: string | null; context: ChargeContext; sale: Sale | null; canPay: boolean; saving: boolean; applyPackage: (packageId: string | null) => void }) {
  return (
    <>
      {appointmentId && context.package?.current && (
        <section className="rounded-2xl border border-brand-soft bg-brand-soft/10 px-5 py-4 space-y-2" data-package-current={context.package.current.code}>
          <span className="flex items-center gap-2 text-sm font-bold text-brand-ink"><Boxes size={16} /> Se paga con el paquete {context.package.current.code}</span>
          <span className="block text-sm text-slate-700">
            {context.package.current.name}.{' '}
            {context.package.current.consumed
              ? `Sesión ya descontada: ${context.package.current.usage_label?.toLowerCase()}.`
              : 'La sesión se descuenta sola al darla por atendida.'}
          </span>
          {!context.package.current.consumed && (
            <span className="block text-xs text-slate-500">
              {context.package.current.late_policy === 'lose' ? 'Si cancela tarde o no llega, la sesión se pierde. Si avisa a tiempo, vuelve al paquete.' : 'Si no llega o cancela, la sesión vuelve al paquete.'}
            </span>
          )}
          <div className="flex flex-wrap items-center gap-3 pt-1">
            <Link href={`/packages/${context.package.current.id}`} className="text-xs font-bold text-brand-accent underline underline-offset-2">Ver el paquete</Link>
            {!context.package.current.consumed && context.package.can_use && (
              <button type="button" data-package-release disabled={saving} onClick={() => applyPackage(null)} className="text-xs font-bold text-slate-600 hover:text-red-600 transition-colors">
                Quitar del paquete y cobrar aparte
              </button>
            )}
          </div>
        </section>
      )}

      {appointmentId && context.membership && !sale && (
        <section className="rounded-2xl border border-brand-soft bg-brand-soft/10 px-5 py-4 space-y-2" data-membership-hint={context.membership.code}>
          <span className="flex items-center gap-2 text-sm font-bold text-brand-ink"><BadgeCheck size={16} /> {context.customer?.name ?? 'El cliente'} tiene la membresía {context.membership.name}</span>
          <p className="text-sm text-slate-600">
            {context.membership.included ? 'Este servicio está incluido en su periodo actual.' : `Tiene ${context.membership.percent} % de descuento.`} El beneficio se aplica al cobrar en el punto de venta.
          </p>
          <Link href={context.membership.pos_url} data-membership-pos className="inline-block text-xs font-bold text-brand-accent underline underline-offset-2">Cobrar en el punto de venta</Link>
        </section>
      )}

      {appointmentId && !context.package?.current && (context.package?.usable.length ?? 0) > 0 && canPay && !(sale && sale.paid > 0) && (
        <section className="rounded-2xl border border-emerald-200 bg-emerald-50/60 px-5 py-4 space-y-3" data-package-usable>
          <span className="flex items-center gap-2 text-sm font-bold text-emerald-900"><Boxes size={16} /> {context.customer?.name ?? 'El cliente'} tiene un paquete con sesiones de este servicio</span>
          {context.package!.usable.map((pkg) => (
            <div key={pkg.id} className="flex items-center justify-between gap-3 rounded-xl bg-white border border-emerald-100 px-3.5 py-2.5">
              <div className="min-w-0">
                <span className="block text-sm font-semibold text-slate-800">{pkg.name}</span>
                <span className="block text-xs text-slate-500">{pkg.code} · quedan {pkg.sessions_available} sin fecha de {pkg.sessions_total} · vence en {pkg.days_left} {pkg.days_left === 1 ? 'día' : 'días'}</span>
              </div>
              {context.package!.can_use && (
                <button type="button" data-package-use={pkg.code} disabled={saving} onClick={() => applyPackage(pkg.id)} className="shrink-0 px-3.5 py-2 text-xs font-bold bg-brand text-white rounded-lg hover:bg-brand-hover transition-colors disabled:opacity-50">
                  Usar paquete
                </button>
              )}
            </div>
          ))}
          <p className="text-xs text-emerald-800">Si usa el paquete, esta cita no se cobra: la sesión se descuenta al darla por atendida.</p>
        </section>
      )}
    </>
  );
}

export function PaymentsList({ context, sale }: { context: ChargeContext; sale: Sale }) {
  return (
    <section className="rounded-2xl border border-slate-200 overflow-hidden flex flex-col" data-payments>
      <div className="px-5 py-3 bg-slate-50/80 border-b border-slate-100">
        <span className={sectionTitle}>Pagos registrados</span>
      </div>
      <PagedList<SalePayment>
        items={sale.payments}
        empty="Sin pagos."
        renderRow={(payment) => (
          <li key={payment.id} className="flex items-center gap-3 px-5 py-3">
            <span className="p-2 rounded-lg bg-brand-soft/20 text-brand-ink shrink-0">{METHOD_ICONS[payment.method] ?? <Wallet size={16} />}</span>
            <span className="flex-1 min-w-0">
              <span className="block text-sm font-semibold text-slate-800">{payment.method_label}{payment.reference ? ` · ${payment.reference}` : ''}</span>
              <span className="block text-xs text-slate-500 truncate">
                {momentOf(payment.at)}{payment.by ? ` · ${payment.by}` : ''}{payment.register ? ` · ${payment.register}` : ''}{payment.change > 0 ? ` · vuelto ${money(payment.change, context?.sale?.currency ?? context?.preview.currency)}` : ''}
              </span>
            </span>
            <span className="text-sm font-bold text-slate-800 tabular-nums">{money(payment.amount, context?.sale?.currency ?? context?.preview.currency)}</span>
          </li>
        )}
      />
    </section>
  );
}

export function InvoiceCard({ context, invoice }: { context: ChargeContext; invoice: NonNullable<Sale['invoice']> }) {
  const vocab = useVocabulary();

  return (
    <section className="rounded-2xl border border-slate-200 overflow-hidden" data-invoice={invoice.number}>
      <div className="flex items-center justify-between gap-3 px-5 py-3 bg-brand text-white">
        <span className="flex items-center gap-2 text-sm font-bold"><Receipt size={16} className="text-brand-soft" /> {invoice.doc_type_label}</span>
        <span className="text-sm font-black tabular-nums">{invoice.number}</span>
      </div>

      <div className="px-5 py-4 space-y-3 text-sm">
        <div>
          <span className="block font-bold text-slate-800">{context.issuer.name}</span>
          <span className="block text-xs text-slate-500">
            {[context.issuer.tax_id ? `RUC ${context.issuer.tax_id}` : 'RUC sin registrar', context.issuer.address].filter(Boolean).join(' · ')}
          </span>
        </div>

        <dl className="grid grid-cols-2 gap-x-4 gap-y-2">
          <div>
            <dt className={sectionTitle}>{vocab.client}</dt>
            <dd className="font-semibold text-slate-800">{invoice.customer_name ?? 'Cliente varios'}</dd>
          </div>
          <div>
            <dt className={sectionTitle}>{invoice.doc_type === 'factura' ? 'RUC' : 'Documento'}</dt>
            <dd className="font-semibold text-slate-800">{invoice.customer_doc_number ?? '—'}</dd>
          </div>
          <div>
            <dt className={sectionTitle}>Emitido</dt>
            <dd className="font-semibold text-slate-800">{momentOf(invoice.issued_at)}</dd>
          </div>
          <div>
            <dt className={sectionTitle}>Total</dt>
            <dd className="font-semibold text-slate-800">{money(invoice.total, context?.sale?.currency ?? context?.preview.currency)} <span className="font-normal text-slate-500">(IGV {money(invoice.tax, context?.sale?.currency ?? context?.preview.currency)})</span></dd>
          </div>
        </dl>

        <div className={`flex items-start gap-2 rounded-lg px-3 py-2 text-xs ${
          invoice.simulated ? 'bg-slate-100 text-slate-600' : invoice.sunat_status === 'rejected' ? 'bg-rose-50 text-rose-700' : invoice.sunat_status === 'pending' || invoice.sunat_status === 'observed' ? 'bg-amber-50 text-amber-800' : 'bg-emerald-50 text-emerald-700'
        }`} data-sunat={invoice.sunat_status}>
          <BadgeCheck size={15} className="shrink-0 mt-0.5" />
          <span>
            <span className="block font-semibold">{invoice.simulated ? 'Comprobante de prueba (simulado)' : SUNAT_LABELS[invoice.sunat_status]}</span>
            {invoice.simulated
              ? 'Este comprobante no se envió a SUNAT: tu empresa aún no conecta su proveedor de facturación electrónica.'
              : invoice.sunat_message}
          </span>
        </div>
      </div>
    </section>
  );
}
