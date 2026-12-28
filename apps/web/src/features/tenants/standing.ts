import type { EmpresasConsolaSchemas } from '@/types/panel';

export type Standing = EmpresasConsolaSchemas['TenantStanding'];
export type StandingTone = Standing['tone'];

export const STANDING_TONE: Record<StandingTone, string> = {
  ok: 'bg-emerald-50 text-emerald-800',
  watch: 'bg-amber-50 text-amber-800',
  risk: 'bg-rose-50 text-rose-700',
  late: 'bg-amber-100 text-amber-900',
  trial: 'bg-sky-50 text-sky-800',
  muted: 'bg-slate-100 text-slate-600',
};

export const STANDING_FILTERS = [
  { id: 'all', label: 'Todos' },
  { id: 'risk', label: 'En riesgo' },
  { id: 'owes', label: 'Deben' },
  { id: 'trial', label: 'En prueba' },
] as const;

export type StandingFilter = (typeof STANDING_FILTERS)[number]['id'];

export const isStandingFilter = (value: string | null | undefined): value is StandingFilter => STANDING_FILTERS.some((item) => item.id === value);

export const matchesStanding = (standing: Standing | null | undefined, filter: StandingFilter) => filter === 'all' || Boolean(standing?.[filter]);
