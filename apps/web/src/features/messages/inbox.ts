import { formatPhone } from '@/lib/phone';
import { timeAgo } from '@/features/notifications/notifications';
import type { ConversationNote, InboxSettings, WhatsAppConversation, WhatsAppInbox, WhatsAppMessage } from './messages';

export const INBOX = '/messages/whatsapp';

export type InboxView = keyof WhatsAppInbox['counts'];

export const VIEWS: { id: InboxView; label: string }[] = [
  { id: 'all', label: 'Todas' },
  { id: 'mine', label: 'Mías' },
  { id: 'unassigned', label: 'Sin responsable' },
  { id: 'unanswered', label: 'Sin responder' },
  { id: 'closed', label: 'Cerradas' },
];

export interface InboxFilters {
  view: InboxView;
  category_id: string;
  source: string;
  assigned_to: string;
  channel: string;
  q: string;
}

const NAMES: Record<Exclude<keyof InboxFilters, 'view'>, string> = {
  category_id: 'categoria',
  source: 'origen',
  assigned_to: 'persona',
  channel: 'canal',
  q: 'buscar',
};

export const filtersFrom = (params: { get: (name: string) => string | null }): InboxFilters => {
  const view = params.get('vista') as InboxView | null;
  return {
    view: VIEWS.some((v) => v.id === view) ? view! : 'all',
    category_id: params.get(NAMES.category_id) ?? '',
    source: params.get(NAMES.source) ?? '',
    assigned_to: params.get(NAMES.assigned_to) ?? '',
    channel: params.get(NAMES.channel) ?? '',
    q: params.get(NAMES.q) ?? '',
  };
};

export const queryOf = (filters: InboxFilters): string => {
  const params = new URLSearchParams();
  if (filters.view !== 'all') params.set('vista', filters.view);
  (Object.keys(NAMES) as (keyof typeof NAMES)[]).forEach((key) => { if (filters[key]) params.set(NAMES[key], filters[key]); });
  const text = params.toString();
  return text ? `?${text}` : '';
};

export const hasFilters = (filters: InboxFilters) => Boolean(filters.category_id || filters.source || filters.assigned_to || filters.channel || filters.q);

export const nameOf = (c: WhatsAppConversation) => c.customer?.name ?? c.contact_name ?? (c.channel === 'email' ? c.email ?? '' : c.phone ? formatPhone(`+${c.phone}`) : `Persona de ${c.channel_label}`);

export const contactOf = (c: WhatsAppConversation) => (c.channel === 'email' ? c.email ?? '' : c.phone ? formatPhone(`+${c.phone}`) : '');

export const agoOf = (iso: string | null | undefined, now = Date.now()): string => (iso ? timeAgo(Math.max(0, Math.floor((now - new Date(iso).getTime()) / 1000))).replace(/^Hace/, 'hace') : '');

export const minutesText = (minutes: number | null): string => {
  if (minutes === null) return '—';
  if (minutes < 1) return 'menos de 1 min';
  if (minutes < 60) return `${minutes} min`;
  const rest = minutes % 60;
  return `${Math.floor(minutes / 60)} h${rest ? ` ${rest} min` : ''}`;
};

export type TimelineItem<M = WhatsAppMessage> = { key: string; at: string; message: M } | { key: string; at: string; note: ConversationNote };

export const timelineOf = <M extends { id: string; at: string | null } = WhatsAppMessage>(messages: M[], notes: ConversationNote[]): TimelineItem<M>[] =>
  [
    ...messages.map((message, order) => ({ key: `m-${message.id}`, at: message.at ?? '', message, order })),
    ...notes.map((note, order) => ({ key: `n-${note.id}`, at: note.created_at, note, order: messages.length + order })),
  ]
    .sort((a, b) => (new Date(a.at).getTime() || 0) - (new Date(b.at).getTime() || 0) || a.order - b.order);

export const quickMatches = (text: string, replies: InboxSettings['quick_replies']) => {
  const found = /^\/([a-z0-9_-]*)$/i.exec(text);
  return found ? replies.filter((reply) => reply.shortcut.startsWith(found[1].toLowerCase())) : [];
};

export const originText = (c: { source: string; channel: string }): string => {
  if (c.source === 'ad') return `Llegó por un anuncio en ${c.channel === 'instagram' ? 'Instagram' : c.channel === 'messenger' ? 'Facebook' : 'Meta'}`;
  if (c.source === 'campaign') return 'Respondió una campaña';
  if (c.source === 'microsite') return 'Llegó desde tu micrositio';
  if (c.source === 'qr') return 'Escaneó tu código QR';
  if (c.source === 'web') return 'Escribió desde el chat de tu página';
  return '';
};

export type RuleDraft = InboxSettings['rules'][number];

export const ruleText = (rule: RuleDraft, settings: Pick<InboxSettings, 'sources' | 'channels' | 'team'>, categories: { id: string; name: string }[]) => {
  const lists = { source: settings.sources, channel: settings.channels };
  const value = rule.match_field === 'category'
    ? categories.find((c) => c.id === rule.match_value)?.name
    : lists[rule.match_field].find((option) => option.value === rule.match_value)?.label;
  return {
    when: { source: 'Si viene de', category: 'Si es', channel: 'Si escribe por' }[rule.match_field],
    value: value ?? 'una opción que ya no existe',
    who: rule.assign_to ? settings.team.find((person) => person.id === rule.assign_to)?.name ?? 'una persona que ya no puede responder' : null,
  };
};

export const shortcutOf = (text: string) => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/^\/+/, '').replace(/\s+/g, '-').replace(/[^a-z0-9_-]/g, '').slice(0, 30);
