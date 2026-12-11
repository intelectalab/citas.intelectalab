import type { ConfiguracionSchemas } from '@/types/panel';

export type CompanyProfileData = ConfiguracionSchemas['CompanyProfileData'];

export const SUBSCRIPTION_STATUS: Record<string, { label: string; badge: string }> = {
  active: { label: 'Activo', badge: 'bg-emerald-50 text-emerald-700' },
  trialing: { label: 'En prueba', badge: 'bg-sky-50 text-sky-700' },
  past_due: { label: 'Pago pendiente', badge: 'bg-amber-50 text-amber-700' },
  canceled: { label: 'Cancelado', badge: 'bg-slate-100 text-slate-500' },
};
