import type { IntegracionesSchemas } from '@/types/panel';

export type Level = IntegracionesSchemas['Level'];

export type ApiResource = IntegracionesSchemas['ApiResource'];

export type ApiKey = IntegracionesSchemas['ApiKey'];

export type Webhook = IntegracionesSchemas['Webhook'];

export type DeliveryStatus = IntegracionesSchemas['DeliveryStatus'];

export type Delivery = IntegracionesSchemas['Delivery'];

export type ApiOverview = IntegracionesSchemas['ApiOverview'];

export type ApiOverviewResponse = IntegracionesSchemas['ApiOverviewResponse'];

export type CalendarFeed = IntegracionesSchemas['CalendarFeed'];

export type CalendarOwner = IntegracionesSchemas['CalendarOwner'];

export type CalendarPayload = IntegracionesSchemas['CalendarPayload'];

export const DELIVERY_TONES: Record<DeliveryStatus, string> = {
  pending: 'bg-slate-100 text-slate-600',
  retrying: 'bg-amber-50 text-amber-800',
  sent: 'bg-emerald-50 text-emerald-700',
  failed: 'bg-rose-50 text-rose-700',
};

export const copyText = async (text: string): Promise<boolean> => {
  try {
    await navigator.clipboard.writeText(text);
    return true;
  } catch {
    return false;
  }
};
