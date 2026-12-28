import { formatPhone } from '@/lib/phone';
import type { ConsolaBandejaSchemas } from '@/types/panel';

export type PlatformInbox = ConsolaBandejaSchemas['PlatformInbox'];
export type PlatformConversation = ConsolaBandejaSchemas['PlatformConversation'];
export type PlatformThread = ConsolaBandejaSchemas['PlatformThread'];
export type PlatformMessage = ConsolaBandejaSchemas['PlatformInboxMessage'];
export type PlatformInboxSettings = ConsolaBandejaSchemas['PlatformInboxSettings'];
export type PlatformInboxOptions = ConsolaBandejaSchemas['PlatformInboxOptions'];
export type PlatformChannels = ConsolaBandejaSchemas['PlatformChannels'];
export type PlatformTemplate = ConsolaBandejaSchemas['PlatformTemplate'];
export type PlatformSuggestion = ConsolaBandejaSchemas['PlatformSuggestion'];

export const PLATFORM_INBOX = '/admin/inbox';

export const MESSAGE_TONES: Record<PlatformMessage['status'], string> = {
  received: 'bg-slate-100 text-slate-600',
  queued: 'bg-sky-50 text-sky-700',
  sent: 'bg-emerald-50 text-emerald-700',
  simulated: 'bg-brand-soft/25 text-brand-ink',
  delivered: 'bg-emerald-50 text-emerald-800',
  read: 'bg-teal-50 text-teal-800',
  failed: 'bg-rose-50 text-rose-700',
  not_sent: 'bg-amber-50 text-amber-800',
};

const phoneOf = (c: PlatformConversation) => (c.phone ? formatPhone(`+${c.phone.replace(/^\+/, '')}`) : '');

export const personOf = (c: PlatformConversation): string => c.lead?.name ?? c.contact_name ?? (phoneOf(c) || c.email || `Persona de ${c.channel_label}`);

export const businessOf = (c: PlatformConversation): string => c.tenant?.name ?? c.lead?.business ?? '';

export const reachOf = (c: PlatformConversation): string => phoneOf(c) || c.email || '';

export const blockedReason = (c: PlatformConversation): string | null => {
  if (c.window_open) return null;
  if (c.channel === 'whatsapp') return 'Pasaron más de 24 horas desde su último mensaje. WhatsApp solo deja escribirle con una plantilla aprobada.';
  return `Pasaron más de 24 horas desde su último mensaje. ${c.channel_label} no deja responder hasta que vuelva a escribir.`;
};

export const fillTemplate = (body: string, params: string[]): string => body.replace(/\{\{(\d+)\}\}/g, (token, n: string) => params[Number(n) - 1]?.trim() || token);
