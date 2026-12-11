import type { ClasesSchemas } from '@/types/panel';
export type ClassState = ClasesSchemas['ClassState'];
export type EnrollmentStatus = ClasesSchemas['ClassEnrollmentStatus'];

export type ClassSession = ClasesSchemas['ClassSession'];

export type ClassEnrollment = ClasesSchemas['ClassEnrollment'];

export type ClassOptions = ClasesSchemas['ClassOptions'];

export type ClassCan = ClasesSchemas['ClassCan'];

export type ClassesBoardData = ClasesSchemas['ClassesBoardData'];

export type ClassDetailData = ClasesSchemas['ClassDetailData'];

export const STATE_BADGES: Record<ClassState, string> = {
  open: 'bg-emerald-50 text-emerald-700',
  full: 'bg-amber-50 text-amber-700',
  running: 'bg-sky-50 text-sky-700',
  done: 'bg-slate-100 text-slate-600',
  cancelled: 'bg-rose-50 text-rose-700',
};

export const ENROLLMENT_BADGES: Record<EnrollmentStatus, string> = {
  enrolled: 'bg-sky-50 text-sky-700',
  waitlist: 'bg-amber-50 text-amber-700',
  attended: 'bg-emerald-50 text-emerald-700',
  no_show: 'bg-rose-50 text-rose-700',
  cancelled: 'bg-slate-100 text-slate-600',
};

export function classDate(date: string): string {
  const [y, m, d] = date.split('-').map(Number);
  return new Date(y, m - 1, d).toLocaleDateString('es-PE', { weekday: 'long', day: 'numeric', month: 'long' });
}

export function shortClassDate(date: string): string {
  const [y, m, d] = date.split('-').map(Number);
  return new Date(y, m - 1, d).toLocaleDateString('es-PE', { weekday: 'short', day: 'numeric', month: 'short' });
}

export function spotsLabel(c: Pick<ClassSession, 'taken' | 'capacity' | 'free'>): string {
  return `${c.taken} de ${c.capacity} inscritos`;
}
