import { formatMoney } from '@/lib/currency';

import type { VentasSchemas } from '@/types/panel';
export type SaleInvoice = VentasSchemas['SaleInvoice'];

export type SalePayment = VentasSchemas['SalePayment'];

export type Sale = VentasSchemas['Sale'];

export type PaymentLink = VentasSchemas['PaymentLink'];

export type PaymentQr = VentasSchemas['PaymentQr'];

export type AppliedCoupon = VentasSchemas['AppliedCoupon'];

export type Coupon = VentasSchemas['Coupon'];

export type TaxDetail = VentasSchemas['TaxDetail'];

export type ChargeContext = VentasSchemas['ChargeContext'];

export type CashMovement = VentasSchemas['CashMovement'];

export type CashSession = VentasSchemas['CashSession'];

export type CashRegister = VentasSchemas['CashRegister'];

export type CashBoardData = VentasSchemas['CashBoardData'];

export type OnlineCashBranch = VentasSchemas['OnlineCashBranch'];

export type OnlineCashPayment = VentasSchemas['OnlineCashPayment'];

export type OnlineCashDay = VentasSchemas['OnlineCashDay'];

export const money = (value: number | string | null | undefined, currency?: string | null): string => formatMoney(value, currency);

export const momentOf = (iso: string | null | undefined): string =>
  iso
    ? new Date(iso).toLocaleString('es-PE', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: false }).replace(/\./g, '')
    : '—';

export const cleanAmount = (text: string): string => {
  const [whole, ...rest] = text.replace(',', '.').replace(/[^\d.]/g, '').split('.');
  return rest.length ? `${whole.slice(0, 7)}.${rest.join('').slice(0, 2)}` : whole.slice(0, 7);
};

export const SUNAT_LABELS: Record<SaleInvoice['sunat_status'], string> = {
  accepted: 'Aceptado por SUNAT',
  observed: 'Aceptado por SUNAT con observaciones',
  pending: 'Pendiente de envío a SUNAT',
  rejected: 'Rechazado por SUNAT',
  not_applicable: 'Comprobante interno',
};

export type SaleRow = VentasSchemas['SaleRow'];

export type UnbilledAppointment = VentasSchemas['UnbilledAppointment'];

export type SaleRefund = VentasSchemas['SaleRefund'];

export type SaleDetail = VentasSchemas['SaleDetail'];

export type SaleCommission = VentasSchemas['SaleCommission'];

export const SALE_STAGES: { id: 'pending' | 'partial' | 'paid'; label: string }[] = [
  { id: 'pending', label: 'Por cobrar' },
  { id: 'partial', label: 'Pago parcial' },
  { id: 'paid', label: 'Pagada' },
];

export type RefundRequest = VentasSchemas['RefundRequest'];

export type PaymentRow = VentasSchemas['PaymentRow'];

export const SALE_BADGES: Record<Sale['status'], string> = {
  pending: 'bg-amber-50 text-amber-700',
  partial: 'bg-sky-50 text-sky-700',
  paid: 'bg-emerald-50 text-emerald-700',
  void: 'bg-slate-100 text-slate-600',
  partially_refunded: 'bg-violet-50 text-violet-600',
  refunded: 'bg-rose-50 text-rose-700',
};

export const nextVisitHint = (visit: { suggested_from?: 'service' | 'history' | null; suggested_days?: number | null; suggested_date?: string | null }): string => {
  if (!visit.suggested_date || !visit.suggested_days) return '';
  const day = new Date(`${visit.suggested_date}T12:00:00`).toLocaleDateString('es-PE', { weekday: 'long', day: 'numeric', month: 'long' });
  const span = `${visit.suggested_days} ${visit.suggested_days === 1 ? 'día' : 'días'}`;
  return visit.suggested_from === 'history'
    ? ` Suele volver cada ${span}: lo ideal sería el ${day}.`
    : ` Lo ideal es que vuelva el ${day} (en ${span}).`;
};
