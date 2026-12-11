import { MONTHS_SHORT as MONTHS } from '@/lib/dates';

import type { MembresiasSchemas, VentasSchemas } from '@/types/panel';
export type MembershipPeriod = MembresiasSchemas['MembershipPeriod'];
export type MembershipStatus = MembresiasSchemas['MembershipStatus'];
export type DiscountScope = MembresiasSchemas['DiscountScope'];

export type MembershipPlanItem = MembresiasSchemas['MembershipPlanItem'];

export type MembershipPlan = MembresiasSchemas['MembershipPlan'];

export type IncludedLeft = MembresiasSchemas['IncludedLeft'];

export type CustomerMembership = MembresiasSchemas['CustomerMembership'];

export type MembershipUsage = MembresiasSchemas['MembershipUsage'];

export type MembershipEvent = MembresiasSchemas['MembershipEvent'];

export type MembershipDetailData = MembresiasSchemas['MembershipDetailData'];

export type MembershipSummary = VentasSchemas['MembershipSummary'];

export type Option = MembresiasSchemas['Option'];

export type MembershipsBoardData = MembresiasSchemas['MembershipsBoardData'];

export const STATUS_BADGES: Record<MembershipStatus, string> = {
  active: 'bg-emerald-50 text-emerald-700',
  grace: 'bg-amber-50 text-amber-700',
  paused: 'bg-sky-50 text-sky-700',
  expired: 'bg-slate-100 text-slate-600',
  cancelled: 'bg-red-50 text-red-600',
};

export const shortDate = (value: string | null): string => {
  if (!value) return '—';
  const [y, m, d] = value.slice(0, 10).split('-').map(Number);
  return `${d} ${MONTHS[m - 1]} ${y}`;
};

export const daysLeftLabel = (m: Pick<CustomerMembership, 'status' | 'days_left' | 'ends_at'> & { grace_until?: string | null; paused_at?: string | null }): string => {
  if (m.status === 'grace') return `Venció el ${shortDate(m.ends_at)}. En gracia hasta el ${shortDate(m.grace_until ?? null)}`;
  if (m.status === 'paused') return `Pausada desde el ${shortDate(m.paused_at ?? null)}`;
  if (m.status === 'cancelled') return 'Cancelada';
  if (m.status !== 'active') return `Venció el ${shortDate(m.ends_at)}`;
  if (m.days_left <= 0) return 'Vence hoy';
  return m.days_left === 1 ? 'Vence mañana' : `Vence en ${m.days_left} días`;
};

export const includedLeftText = (items: IncludedLeft[]): string =>
  items.map((i) => `${i.name}: ${i.left === 0 ? 'ya usó' : i.left === 1 ? 'queda 1' : `quedan ${i.left}`} de ${i.sessions}`).join(' · ');
