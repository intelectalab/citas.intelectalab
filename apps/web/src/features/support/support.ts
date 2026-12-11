import type { SoporteSchemas } from '@/types/panel';

export type TicketStatus = SoporteSchemas['TicketStatus'];

export type Ticket = SoporteSchemas['Ticket'];

export type TicketMessage = SoporteSchemas['TicketMessage'];

export type Option = SoporteSchemas['Option'];

export const STATUS_TONE: Record<TicketStatus, string> = {
  open: 'bg-sky-50 text-sky-700',
  in_progress: 'bg-violet-50 text-violet-700',
  waiting: 'bg-amber-50 text-amber-800',
  resolved: 'bg-emerald-50 text-emerald-700',
};

export const PRIORITY_TONE: Record<Ticket['priority'], string> = {
  low: 'bg-slate-100 text-slate-600',
  normal: 'bg-slate-100 text-slate-700',
  high: 'bg-amber-50 text-amber-800',
  urgent: 'bg-rose-50 text-rose-700',
};

export const dateTime = (iso: string | null | undefined) =>
  iso ? new Date(iso).toLocaleString('es-PE', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }) : '—';

export const ATTACHMENT_ACCEPT = 'image/png,image/jpeg,image/webp,image/gif,application/pdf';
