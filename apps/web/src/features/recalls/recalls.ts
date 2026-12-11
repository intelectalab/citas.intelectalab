import type { ControlesSchemas } from '@/types/panel';
export type RecallStatus = ControlesSchemas['RecallStatus'];

export type Recall = ControlesSchemas['Recall'];

export const RECALL_STATUS_STYLES: Record<RecallStatus, string> = {
  pending: 'bg-amber-50 text-amber-700',
  notified: 'bg-sky-50 text-sky-700',
  booked: 'bg-violet-50 text-violet-600',
  done: 'bg-emerald-50 text-emerald-700',
  cancelled: 'bg-slate-100 text-slate-500',
};

export const ORIGIN_LABELS: Record<Recall['origin'], string> = {
  record: 'Ficha de atención',
  service: 'Lo pide el servicio',
  manual: 'Registrado a mano',
};

export const dueLabel = (days: number): string => {
  if (days === 0) return 'Hoy';
  if (days === 1) return 'Mañana';
  if (days === -1) return 'Venció ayer';
  if (days < 0) return `Venció hace ${-days} días`;
  if (days < 30) return `En ${days} ${days === 1 ? 'día' : 'días'}`;
  const weeks = Math.round(days / 7);
  return weeks < 9 ? `En ${weeks} semanas` : `En ${Math.round(days / 30)} meses`;
};

export const dueTone = (days: number): { bucket: 'overdue' | 'week' | 'later'; text: string } => {
  if (days < 0) return { bucket: 'overdue', text: 'text-rose-700' };
  if (days <= 7) return { bucket: 'week', text: 'text-amber-700' };
  return { bucket: 'later', text: 'text-slate-500' };
};
