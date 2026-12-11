import type { SitioSchemas } from '@/types/panel';
export type Lead = SitioSchemas['WebLead'];

export type LeadEvent = SitioSchemas['LeadEvent'];

export type LeadDetailData = SitioSchemas['WebLeadDetail'];

export const STAGE_TONE: Record<Lead['stage'], string> = {
  new: 'bg-sky-50 text-sky-700',
  contacted: 'bg-violet-50 text-violet-700',
  trial: 'bg-amber-50 text-amber-800',
  paid: 'bg-emerald-50 text-emerald-700',
  lost: 'bg-slate-100 text-slate-600',
};

export const when = (iso: string | null) =>
  iso ? new Date(iso).toLocaleString('es-PE', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'America/Lima' }) : '';
