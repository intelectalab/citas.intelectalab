import type { PresupuestosSchemas } from '@/types/panel';

export type QuoteRules = PresupuestosSchemas['QuoteRules'];

export type QuotePlan = PresupuestosSchemas['QuotePlan'];

export type QuoteCancelPreview = PresupuestosSchemas['QuoteCancelPreview'];

export type QuoteItemRow = PresupuestosSchemas['QuoteItemRow'];

export type QuoteInstallmentRow = PresupuestosSchemas['QuoteInstallmentRow'];

export type QuoteHistoryRow = PresupuestosSchemas['QuoteHistoryRow'];

export type QuoteRow = PresupuestosSchemas['QuoteRow'];

export type QuotesBoardData = PresupuestosSchemas['QuotesBoardData'];

export const QUOTE_STATUS_BADGES: Record<QuoteRow['status'], string> = {
  draft: 'bg-slate-100 text-slate-700',
  sent: 'bg-sky-50 text-sky-700',
  accepted: 'bg-emerald-50 text-emerald-700',
  rejected: 'bg-rose-50 text-rose-700',
  expired: 'bg-amber-50 text-amber-800',
  cancelled: 'bg-slate-100 text-slate-600',
};

export const INSTALLMENT_STATUS_BADGES: Record<QuoteInstallmentRow['status'], string> = {
  pending: 'bg-amber-50 text-amber-800',
  paid: 'bg-emerald-50 text-emerald-700',
  overdue: 'bg-rose-50 text-rose-700',
  cancelled: 'bg-slate-100 text-slate-600',
};
