import type { SitioSchemas } from '@/types/panel';

export type Lead = SitioSchemas['WebLead'];
export type LeadEvent = SitioSchemas['LeadEvent'];
export type LeadDetailData = SitioSchemas['WebLeadDetail'];
export type LeadBoardData = SitioSchemas['WebLeadsList'];
export type LeadColumn = SitioSchemas['LeadColumn'];
export type LeadTask = SitioSchemas['LeadTask'];
export type LeadProposal = SitioSchemas['LeadProposal'];
export type Stage = Lead['stage'];
export type LeadOptions = Pick<LeadBoardData, 'stages' | 'sources' | 'heard_from' | 'business_types' | 'channels' | 'owners' | 'plans' | 'lost_reasons'>;

export const NO_OPTIONS: LeadOptions = { stages: [], sources: [], heard_from: [], business_types: [], channels: [], owners: [], plans: [], lost_reasons: [] };

export const card = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs';

export const STAGE_LABEL: Record<Stage, string> = { new: 'Nuevo', contacted: 'Contactado', demo: 'Demostración', trial: 'En prueba', paid: 'Pagó', lost: 'Perdido' };

export const STAGE_TONE: Record<Stage, string> = {
  new: 'bg-sky-50 text-sky-700',
  contacted: 'bg-violet-50 text-violet-700',
  demo: 'bg-orange-50 text-orange-800',
  trial: 'bg-amber-50 text-amber-800',
  paid: 'bg-emerald-50 text-emerald-700',
  lost: 'bg-slate-100 text-slate-600',
};

export const INTEREST_TONE = {
  hot: 'bg-rose-50 text-rose-700',
  warm: 'bg-amber-50 text-amber-800',
  cold: 'bg-slate-100 text-slate-600',
} as const;

const ZONE = 'America/Lima';

export const when = (iso: string | null | undefined) =>
  iso ? new Date(iso).toLocaleString('es-PE', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: ZONE }) : '';

export const shortWhen = (iso: string) =>
  new Date(iso).toLocaleString('es-PE', { weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', timeZone: ZONE });

export const limaDay = (value: Date | string = new Date()) => new Date(value).toLocaleDateString('en-CA', { timeZone: ZONE });

export const limaTime = (iso: string) => new Date(iso).toLocaleTimeString('en-GB', { timeZone: ZONE, hour: '2-digit', minute: '2-digit' });

export const addDays = (days: number) => limaDay(new Date(Date.now() + days * 86400000));

export const isLate = (iso: string) => limaDay(iso) < limaDay();

export const money = (symbol: string, value: string | number | null | undefined) =>
  `${symbol} ${Number(value ?? 0).toLocaleString('es-PE', { minimumFractionDigits: Number(value ?? 0) % 1 ? 2 : 0, maximumFractionDigits: 2 })}`;

export const pct = (value: number | null | undefined) => (value === null || value === undefined ? '—' : `${value.toLocaleString('es-PE')} %`);

export const isConflict = (error: unknown) => (error as { response?: { status?: number } })?.response?.status === 409;

export const waLink = (phone: string, text = '') => {
  const digits = phone.replace(/\D/g, '');
  return `https://wa.me/${digits.length === 9 ? `51${digits}` : digits}${text ? `?text=${encodeURIComponent(text)}` : ''}`;
};

export const fillText = (body: string, lead: Lead, product: string) =>
  body.replaceAll('{nombre}', lead.name.split(' ')[0]).replaceAll('{negocio}', lead.business || 'tu negocio').replaceAll('{producto}', product);

export const daysText = (days: number) => (days === 0 ? 'Llegó hoy a esta etapa' : `${days} ${days === 1 ? 'día' : 'días'} en esta etapa`);
