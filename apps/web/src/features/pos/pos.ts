import { MONTHS_SHORT as MONTHS } from '@/lib/dates';
import type { AppliedCoupon } from '@/features/sales/sales';
import type { PickedCustomer } from '@/features/customers/components/CustomerPicker';
import type { PackagePlan, ScheduleDetails } from '@/features/packages/packages';
import type { MembershipPlan, MembershipSummary } from '@/features/memberships/memberships';

import type { VentasSchemas } from '@/types/panel';
export type CartItemType = VentasSchemas['CartItemType'];

export type GiftCardDetails = VentasSchemas['GiftCardDetails'];

export interface CartItem {
  type: CartItemType;
  id: string;
  quantity: number;
  professional_id?: string | null;
  label: string;
  unit_price: number;
  details?: ScheduleDetails | null;
  gift?: GiftCardDetails | null;
  no_membership?: boolean;
  discount_percent?: number | null;
  price?: number | null;
  description?: string | null;
}

export interface Cart {
  saleId: string | null;
  code: string | null;
  editBlocked: string | null;
  customer: PickedCustomer | null;
  coupon: string;
  discount: string;
  discountReason: string;
  tip: string;
  tipProfessional: string;
  items: CartItem[];
}

export type PendingAppointment = VentasSchemas['PendingAppointment'];

export type PendingSale = VentasSchemas['PendingSale'];

export type PosService = VentasSchemas['PosService'];

export type PosProduct = VentasSchemas['PosProduct'];

export type PosBoard = VentasSchemas['PosBoard'];

export type PreviewLine = VentasSchemas['PreviewLine'];

export type CartPreview = VentasSchemas['CartPreview'];

export type LoadedCart = VentasSchemas['LoadedCart'];

export type WalkInOptions = VentasSchemas['WalkInOptions'];

export const emptyCart = (): Cart => ({ saleId: null, code: null, editBlocked: null, customer: null, coupon: '', discount: '', discountReason: '', tip: '', tipProfessional: '', items: [] });

const WEEKDAYS = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];

export const whenOf = (local: string, today: boolean): string => {
  const [date, time] = local.split('T');
  if (today) return `Hoy ${time}`;
  const [y, m, d] = date.split('-').map(Number);
  const day = new Date(y, m - 1, d);
  return `${WEEKDAYS[day.getDay()]} ${d} ${MONTHS[m - 1]} · ${time}`;
};
