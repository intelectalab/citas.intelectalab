import type { PickedCustomer } from '@/features/customers/components/CustomerPicker';
import type { ChargeContext } from '@/features/sales/sales';
import { emptyCart, type Cart, type CartItem, type PendingAppointment, type PendingSale } from '../pos';

export type Tab = 'pending' | 'services' | 'products' | 'packages' | 'memberships' | 'gift_cards' | 'custom';

export type NextVisit = NonNullable<ChargeContext['next_visit']>;

export const newLineId = () => (typeof crypto !== 'undefined' && 'randomUUID' in crypto
  ? crypto.randomUUID()
  : 'xxxxxxxx-xxxx-4xxx-8xxx-xxxxxxxxxxxx'.replace(/x/g, () => Math.floor(Math.random() * 16).toString(16)));

export const nextVisitUrl = (visit: NextVisit) => `/agenda?${new URLSearchParams({
  nueva: '1',
  cliente: visit.customer_id,
  servicio: visit.service_id,
  sede: visit.branch_id,
  ...(visit.professional_id ? { profesional: visit.professional_id } : {}),
  ...(visit.dependent_id ? { dependiente: visit.dependent_id } : {}),
  ...(visit.suggested_date ? { fecha: visit.suggested_date } : {}),
}).toString()}`;

export type PendingEntry = { kind: 'sale'; sale: PendingSale } | { kind: 'appointment'; appointment: PendingAppointment };

export const STORAGE_KEY = 'pos-cart';

export const tileClass = 'rounded-2xl border border-slate-200/80 bg-white p-4 flex flex-col gap-2 min-h-[8.5rem]';
export const addButton = 'mt-auto self-start flex items-center gap-1.5 px-3 py-1.5 text-xs font-bold rounded-lg bg-brand text-white hover:bg-brand-hover transition-colors disabled:bg-slate-100 disabled:text-slate-400';
export const stepButton = 'p-1 rounded-md border border-slate-200 text-slate-600 hover:bg-slate-50 disabled:opacity-40';

export const cartOwner = (): string => {
  try {
    return String(JSON.parse(localStorage.getItem('user') ?? 'null')?.id ?? '');
  } catch {
    return '';
  }
};

export const readStored = (): Cart | null => {
  try {
    const raw = sessionStorage.getItem(STORAGE_KEY);
    if (!raw) return null;
    const { owner, ...saved } = JSON.parse(raw);
    if (owner !== cartOwner()) {
      sessionStorage.removeItem(STORAGE_KEY);
      return null;
    }
    return { ...emptyCart(), ...saved };
  } catch {
    return null;
  }
};

export const store = (cart: Cart) => {
  try {
    if (cart.items.length || cart.saleId) sessionStorage.setItem(STORAGE_KEY, JSON.stringify({ ...cart, owner: cartOwner() }));
    else sessionStorage.removeItem(STORAGE_KEY);
  } catch {
  }
};

export const fullName = (customer: PickedCustomer | null) => (customer ? `${customer.first_name} ${customer.last_name}` : '');

export const toLine = ({ type, id, quantity, professional_id, details, gift, no_membership, discount_percent, price, description }: CartItem) => ({
  type,
  id,
  quantity,
  professional_id: professional_id || null,
  ...(type === 'package' && details ? { details } : {}),
  ...(type === 'gift_card' && gift ? { details: gift } : {}),
  ...(no_membership ? { no_membership: true } : {}),
  ...(discount_percent && discount_percent > 0 ? { discount_percent } : {}),
  ...(price !== undefined && price !== null ? { price } : {}),
  ...(type === 'custom' ? { description } : {}),
});

export const LINE_DISCOUNT_TYPES = ['service', 'product', 'appointment', 'custom'];

export const PRICED_TYPES = ['service', 'product', 'appointment'];
