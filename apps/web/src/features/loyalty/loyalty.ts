import type { FidelizacionSchemas } from '@/types/panel';

export type LoyaltyRules = FidelizacionSchemas['LoyaltyRules'];

export type LoyaltyCustomerRow = FidelizacionSchemas['LoyaltyCustomerRow'];

export type PointMovementRow = FidelizacionSchemas['PointMovementRow'];

export type GiftCardRow = FidelizacionSchemas['GiftCardRow'];

export type GiftCardMovementRow = FidelizacionSchemas['GiftCardMovementRow'];

export type LoyaltySummary = FidelizacionSchemas['LoyaltySummary'];

export type ReferralRow = FidelizacionSchemas['ReferralRow'];

export type LoyaltyBoardData = FidelizacionSchemas['LoyaltyBoardData'];

export const TIER_BADGES: Record<string, string> = {
  gold: 'bg-amber-50 text-amber-800',
  silver: 'bg-slate-100 text-slate-700',
  bronze: 'bg-orange-50 text-orange-800',
};

export const REFERRAL_BADGES: Record<ReferralRow['status'], string> = {
  pending: 'bg-amber-50 text-amber-800',
  rewarded: 'bg-emerald-50 text-emerald-700',
  void: 'bg-slate-100 text-slate-600',
};

export const POINT_TYPE_BADGES: Record<PointMovementRow['type'], string> = {
  earn: 'bg-emerald-50 text-emerald-700',
  redeem: 'bg-sky-50 text-sky-700',
  adjust: 'bg-amber-50 text-amber-800',
  referral: 'bg-violet-50 text-violet-700',
  expire: 'bg-slate-100 text-slate-600',
  reversal: 'bg-rose-50 text-rose-700',
};

export const GIFT_CARD_STATUS_BADGES: Record<GiftCardRow['status'], string> = {
  active: 'bg-emerald-50 text-emerald-700',
  redeemed: 'bg-sky-50 text-sky-700',
  expired: 'bg-amber-50 text-amber-800',
  cancelled: 'bg-slate-100 text-slate-600',
};

export const GIFT_CARD_TX_BADGES: Record<GiftCardMovementRow['type'], string> = {
  issue: 'bg-emerald-50 text-emerald-700',
  redeem: 'bg-sky-50 text-sky-700',
  refund: 'bg-amber-50 text-amber-800',
  extend: 'bg-violet-50 text-violet-700',
  cancel: 'bg-rose-50 text-rose-700',
};

export type GiftCardAction = 'redeem' | 'extend' | 'cancel' | 'resend' | 'block' | 'unblock';

export const deliveryLabel = (row: Pick<GiftCardRow, 'delivery_state' | 'deliver_at'>): string => {
  if (row.delivery_state === 'scheduled' && row.deliver_at) return `se envía el ${new Date(row.deliver_at).toLocaleDateString('es-PE', { day: 'numeric', month: 'long' })}`;
  if (row.delivery_state === 'failed') return 'el correo no salió';
  return row.delivery_state === 'sent' ? 'enviada' : 'enviando';
};
