import type { ClientesSchemas } from '@/types/panel';
import type { MensajesSchemas } from '@/types/panel';
export type MessageStatus = MensajesSchemas['MessageStatus'];

export type Message = MensajesSchemas['Message'];

export type EmailState = MensajesSchemas['EmailState'];

export type EmailConfig = MensajesSchemas['EmailConfig'];

export type EmailStatus = MensajesSchemas['EmailStatus'];

export type MessagesBoard = MensajesSchemas['MessagesBoard'];

export type MessagesPage = MensajesSchemas['MessagesPage'];

export type NoticeSetting = MensajesSchemas['NoticeSetting'];

export type MessagingSettingsData = MensajesSchemas['MessagingSettingsData'];

export type EmailDesign = MensajesSchemas['EmailDesign'];

export type Consents = ClientesSchemas['Consents'];

export const MESSAGE_BADGES: Record<MessageStatus, string> = {
  scheduled: 'bg-violet-50 text-violet-700',
  queued: 'bg-sky-50 text-sky-700',
  sent: 'bg-emerald-50 text-emerald-700',
  simulated: 'bg-brand-soft/25 text-brand-ink',
  delivered: 'bg-emerald-50 text-emerald-800',
  read: 'bg-teal-50 text-teal-800',
  failed: 'bg-rose-50 text-rose-700',
  not_sent: 'bg-amber-50 text-amber-800',
  cancelled: 'bg-slate-100 text-slate-600',
};

export const EMAIL_BADGES: Record<EmailState, string> = {
  none: 'bg-amber-50 text-amber-800 border-amber-200',
  platform: 'bg-emerald-50 text-emerald-800 border-emerald-200',
  simulated: 'bg-brand-soft/15 text-brand-ink border-brand-soft/50',
  untested: 'bg-sky-50 text-sky-800 border-sky-200',
  ok: 'bg-emerald-50 text-emerald-800 border-emerald-200',
  error: 'bg-rose-50 text-rose-800 border-rose-200',
};

export const outcomeOf = (message: Message, what: string): { ok: boolean; text: string } => {
  switch (message.status) {
    case 'sent':
    case 'delivered':
    case 'read': return { ok: true, text: `Se envió ${what} a ${message.to}.` };
    case 'simulated': return { ok: true, text: `Simulado: ${what} se armó para ${message.to}, pero no salió porque tu empresa está en "Probar sin enviar". Lo ves en Mensajes.` };
    case 'queued': return { ok: true, text: `${what.charAt(0).toUpperCase()}${what.slice(1)} está saliendo hacia ${message.to}. Lo ves en Mensajes.` };
    default: return { ok: false, text: message.error ?? 'No se pudo enviar.' };
  }
};

export const STARTERS: { id: string; label: string; subject: string; body: (name: string, company: string) => string }[] = [
  { id: 'blank', label: 'En blanco', subject: '', body: (name, company) => `Hola ${name}:\n\n\n\n${company}` },
  { id: 'results', label: 'Resultados listos', subject: 'Tus resultados están listos', body: (name, company) => `Hola ${name}:\n\nTus resultados ya están listos. Puedes recogerlos en nuestra sede o te los explicamos en tu próxima cita.\n\n${company}` },
  { id: 'control', label: 'Te toca tu control', subject: 'Te toca tu próximo control', body: (name, company) => `Hola ${name}:\n\nYa se acerca la fecha de tu próximo control. Escríbenos o resérvalo en nuestro portal.\n\n${company}` },
  { id: 'hours', label: 'Cambio de horario', subject: 'Cambio en nuestro horario de atención', body: (name, company) => `Hola ${name}:\n\nTe contamos que cambiará nuestro horario de atención. \n\nGracias por tu preferencia.\n\n${company}` },
];

export type WhatsAppState = MensajesSchemas['WhatsAppState'];

export type WhatsAppStatus = MensajesSchemas['WhatsAppStatus'];

export type WhatsAppMessageStatus = MensajesSchemas['WhatsAppMessageStatus'];

export type WhatsAppConversation = MensajesSchemas['WhatsAppConversation'];

export type WhatsAppMessage = MensajesSchemas['WhatsAppMessage'];

export type WhatsAppThread = MensajesSchemas['WhatsAppThread'];

export type WhatsAppInbox = MensajesSchemas['WhatsAppInbox'];

export type InboxSettings = MensajesSchemas['InboxSettings'];

export type InboxSources = MensajesSchemas['InboxSources'];

export type ConversationCategory = MensajesSchemas['ConversationCategory'];

export type ConversationNote = MensajesSchemas['ConversationNote'];

export type MetaInboxStatus = MensajesSchemas['MetaInboxStatus'];

export type ProcessResult = MensajesSchemas['ProcessResult'];

export type EmailPreviewData = MensajesSchemas['EmailPreview'];

export type CustomerChannels = MensajesSchemas['CustomerChannels'];

export type AssistantSimulation = MensajesSchemas['AssistantSimulation'];

export const WHATSAPP_BADGES: Record<WhatsAppState, string> = {
  not_ready: 'bg-amber-50 text-amber-800 border-amber-200',
  none: 'bg-slate-50 text-slate-700 border-slate-200',
  simulated: 'bg-brand-soft/15 text-brand-ink border-brand-soft/50',
  untested: 'bg-sky-50 text-sky-800 border-sky-200',
  ok: 'bg-emerald-50 text-emerald-800 border-emerald-200',
  error: 'bg-rose-50 text-rose-800 border-rose-200',
};

export const WA_MESSAGE_BADGES: Record<WhatsAppMessageStatus, string> = {
  received: 'bg-slate-100 text-slate-600',
  queued: 'bg-sky-50 text-sky-700',
  sent: 'bg-emerald-50 text-emerald-700',
  simulated: 'bg-brand-soft/25 text-brand-ink',
  delivered: 'bg-emerald-50 text-emerald-800',
  read: 'bg-teal-50 text-teal-800',
  failed: 'bg-rose-50 text-rose-700',
};
