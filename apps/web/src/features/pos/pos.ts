import { MONTHS_SHORT as MONTHS } from '@/lib/dates';
import type { AppliedCoupon } from '@/features/sales/sales';
import type { PickedCustomer } from '@/features/customers/components/CustomerPicker';
import type { PackagePlan, ScheduleDetails } from '@/features/packages/packages';
import type { MembershipPlan, MembershipSummary } from '@/features/memberships/memberships';

export type CartItemType = 'appointment' | 'service' | 'product' | 'package' | 'membership' | 'gift_card';

export interface GiftCardDetails {
  amount: number;
  recipient_name?: string | null;
  recipient_email?: string | null;
}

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
  items: CartItem[];
}

export interface PendingAppointment {
  id: string;
  code: string;
  starts_at: string;
  today: boolean;
  status: string;
  status_name: string;
  customer: { id: string; name: string } | null;
  service: string | null;
  professional: { id: string; name: string } | null;
  price: number;
  currency?: string;
}

export interface PendingSale {
  id: string;
  code: string;
  status: 'pending' | 'partial';
  created_at: string;
  customer: { id: string; name: string } | null;
  by: string | null;
  detail: string;
  total: number;
  balance: number;
  paid?: number;
  deposit?: number;
  currency?: string;
}

export interface PosService {
  id: string;
  name: string;
  price: number;
  duration_minutes: number;
  category: string | null;
  professional_ids: string[];
}

export interface PosProduct {
  id: string;
  name: string;
  sku: string;
  price: number;
  category: string | null;
  track_stock?: boolean;
  stock?: number | null;
}

export interface PosBoard {
  branches: { id: string; name: string }[];
  branch_id: string | null;
  currency: string;
  tax: { rate: number; included: boolean };
  discounts?: { tips_enabled: boolean; max_discount: number; can_exceed: boolean; ready: boolean };
  products_ready: boolean;
  can: { create: boolean; edit: boolean; charge: boolean; walk_in: boolean; products: boolean; packages?: boolean };
  packages_enabled?: boolean;
  memberships_enabled?: boolean;
  gift_cards_enabled?: boolean;
  inventory_enabled?: boolean;
  allow_negative_stock?: boolean;
  pending: { appointments: PendingAppointment[]; sales: PendingSale[] };
  services: PosService[];
  products: PosProduct[];
  packages?: PackagePlan[];
  memberships?: MembershipPlan[];
  professionals: { id: string; display_name: string }[];
}

export interface PreviewLine {
  type: CartItemType;
  id: string;
  description: string;
  quantity: number;
  unit_price: number;
  discount?: number;
  discount_percent?: number | null;
  total: number;
  membership?: { code: string; included: number; label: string } | null;
  membership_plan?: { period_label: string; benefits_text: string; renews: boolean; replaces?: { code: string; name: string; ends_at: string } | null } | null;
  no_membership?: boolean;
  professional: { id: string; name: string } | null;
  appointment: { code: string; starts_at: string; status: string } | null;
  details?: ScheduleDetails | null;
  package?: { sessions: number; booking_mode: 'free' | 'scheduled'; schedule_label: string; scheduled: number } | null;
}

export interface CartPreview {
  branch_id: string;
  customer: PickedCustomer | null;
  lines: PreviewLine[];
  totals: { subtotal: number; discount: number; manual_discount?: number; tip?: number; tax: number; total: number; tax_rate: number; prices_include_tax: boolean; currency: string; tax_detail?: import('@/features/sales/sales').TaxDetail | null };
  coupon: AppliedCoupon | null;
  membership?: MembershipSummary | null;
}

export interface LoadedCart {
  sale_id: string;
  code: string;
  status: string;
  branch_id: string;
  customer: PickedCustomer | null;
  coupon_code: string | null;
  manual_discount?: number;
  discount_reason?: string | null;
  tip?: number;
  edit_blocked: string | null;
  items: { type: CartItemType; id: string; quantity: number; professional_id: string | null; no_membership?: boolean; discount_percent?: number | null; details?: (ScheduleDetails & Partial<GiftCardDetails>) | null }[];
}

export interface WalkInOptions {
  now: string;
  duration_minutes: number;
  price: number;
  currency: string;
  professionals: { id: string; display_name: string; free_now: boolean; now_reason: string | null; slots: string[] }[];
}

export const emptyCart = (): Cart => ({ saleId: null, code: null, editBlocked: null, customer: null, coupon: '', discount: '', discountReason: '', tip: '', items: [] });

const WEEKDAYS = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];

export const whenOf = (local: string, today: boolean): string => {
  const [date, time] = local.split('T');
  if (today) return `Hoy ${time}`;
  const [y, m, d] = date.split('-').map(Number);
  const day = new Date(y, m - 1, d);
  return `${WEEKDAYS[day.getDay()]} ${d} ${MONTHS[m - 1]} · ${time}`;
};
