import type { CulqiCheckoutConfig } from './culqi';
import type { FacturacionSchemas } from '@/types/panel';

export type BillingState = FacturacionSchemas['BillingState'];

export type CulqiAction = FacturacionSchemas['CulqiAction'];

export type CancelOffer = FacturacionSchemas['CancelOffer'];

export type CancellationInfo = FacturacionSchemas['CancellationInfo'];

export type BillingNotice = FacturacionSchemas['BillingNotice'];

export type BillingBannerItem = FacturacionSchemas['BillingBannerItem'];

export type PlanAddonsInfo = FacturacionSchemas['PlanAddonsInfo'];

export type AddonPreview = FacturacionSchemas['AddonPreview'];

export type Billing = FacturacionSchemas['Billing'];

export type TransferAccount = FacturacionSchemas['TransferAccount'];

export type TransferPayment = FacturacionSchemas['TransferPayment'];

export type PlanPayment = FacturacionSchemas['PlanPayment'];

export type PlanInvoice = FacturacionSchemas['PlanInvoice'];

export type PlanDocument = FacturacionSchemas['PlanDocument'];

export type BillingDetails = FacturacionSchemas['BillingDetails'];

export type DataExport = FacturacionSchemas['DataExport'];

export type PlanPreview = FacturacionSchemas['PlanPreview'];

export type PlanOption = FacturacionSchemas['PlanOption'];

export type BillingPayload = FacturacionSchemas['BillingPayload'];

export const BILLING_STATES: Record<BillingState, { label: string; badge: string }> = {
  trial: { label: 'En prueba', badge: 'bg-sky-50 text-sky-700' },
  active: { label: 'Activo', badge: 'bg-emerald-50 text-emerald-700' },
  grace: { label: 'Pago vencido', badge: 'bg-amber-50 text-amber-800' },
  locked: { label: 'Solo lectura', badge: 'bg-rose-50 text-rose-700' },
  none: { label: 'Sin plan', badge: 'bg-slate-100 text-slate-600' },
};

export const PAYMENT_KINDS: Record<PlanPayment['kind'], string> = {
  link: 'Pago en línea',
  card: 'Tarjeta guardada',
  charge: 'Cobro automático',
  transfer: 'Transferencia',
};

export const PAYMENT_STATUS: Record<PlanPayment['status'], { label: string; badge: string }> = {
  pending: { label: 'Pendiente', badge: 'bg-slate-100 text-slate-600' },
  review: { label: 'En revisión', badge: 'bg-amber-50 text-amber-800' },
  rejected: { label: 'No confirmado', badge: 'bg-rose-50 text-rose-700' },
  paid: { label: 'Listo', badge: 'bg-emerald-50 text-emerald-700' },
  failed: { label: 'Rechazado', badge: 'bg-rose-50 text-rose-700' },
  cancelled: { label: 'Anulado', badge: 'bg-slate-100 text-slate-600' },
  expired: { label: 'Vencido', badge: 'bg-slate-100 text-slate-600' },
};

export const INVOICE_REASONS: Record<string, string> = {
  subscription_create: 'Primer pago',
  subscription_cycle: 'Cobro a la tarjeta',
  online: 'Pago en línea',
  topup: 'Recarga de saldo para correos',
  manual: 'Registrado por la plataforma',
  transfer: 'Transferencia',
  subscription_upgrade: 'Cambio a un plan mayor',
  addon: 'Complemento',
  cycle_change: 'Paso a pago anual',
};

export const cycleLabel = (cycle: string | null | undefined) => (cycle === 'yearly' ? 'al año' : 'al mes');

export const cardLabel = (card: Billing['card']) => {
  if (!card || card.status !== 'authorized') return null;
  const brand = card.brand ? card.brand.charAt(0).toUpperCase() + card.brand.slice(1) : 'Tarjeta';
  const base = card.last4 ? `${brand} terminada en ${card.last4}` : brand;
  return card.expiry ? `${base} · vence ${card.expiry.label}` : base;
};

export const PROVIDER_LABELS: Record<string, string> = { culqi: 'Culqi', mercadopago: 'Mercado Pago', simulated: 'la simulación' };

export const providerLabel = (provider: string | null | undefined) => (provider ? PROVIDER_LABELS[provider] ?? provider : 'la pasarela');

export const transferAllowed = (billing: Billing, cycle: string | null | undefined) => Boolean(billing.methods?.transfer) && (billing.methods?.transfer_cycles ?? ['monthly', 'yearly']).includes(cycle ?? 'monthly');

export const asClause = (text: string) => text.trim().replace(/\.$/, '').replace(/^\p{Lu}(?!\p{Lu})/u, (letter) => letter.toLowerCase());
