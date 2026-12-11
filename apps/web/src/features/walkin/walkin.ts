import type { SinCitaSchemas } from '@/types/panel';
export type WalkinStatus = SinCitaSchemas['WalkinStatus'];

export type WalkinEntry = SinCitaSchemas['WalkinEntry'];

export type WalkinSummary = SinCitaSchemas['WalkinSummary'];

export type WalkinContext = SinCitaSchemas['WalkinContext'];

export type WalkinChoices = SinCitaSchemas['WalkinChoices'];

export type WalkinCandidate = SinCitaSchemas['WalkinCandidate'];

export const WALKIN_STATUS_STYLES: Record<WalkinStatus, string> = {
  waiting: 'bg-amber-50 text-amber-700',
  serving: 'bg-teal-50 text-teal-700',
  done: 'bg-emerald-50 text-emerald-700',
  left: 'bg-slate-100 text-slate-600',
};

export const LONG_WAIT = 30;

export function formatWaitLabel(minutes: number | null): string {
  if (minutes === null) return 'Sin espacio hoy';
  if (minutes <= 0) return 'Pasa ahora';
  if (minutes < 60) return `~${minutes} min`;
  const h = Math.floor(minutes / 60);
  const m = minutes % 60;
  return m > 0 ? `~${h} h ${m} min` : `~${h} h`;
}

export function choiceLabel(name: string, minutes: number | null, at: string | null): string {
  if (minutes === null) return `${name} · sin espacio hoy`;
  return `${name} · ${minutes <= 0 ? 'libre ahora' : `${formatWaitLabel(minutes)} (${at})`}`;
}
