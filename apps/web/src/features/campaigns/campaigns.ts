import type { CampanasSchemas } from '@/types/panel';
export type CampaignStatus = CampanasSchemas['CampaignStatus'];

export type EmailState = CampanasSchemas['EmailState'];

export type WhatsAppState = CampanasSchemas['WhatsAppState'];

export type CampaignChannel = CampanasSchemas['CampaignChannel'];

export type ChannelResults = CampanasSchemas['ChannelResults'];

export type CampaignResults = CampanasSchemas['CampaignResults'];

export type QuotaState = CampanasSchemas['QuotaState'];

export type WhatsAppTemplate = CampanasSchemas['WhatsAppTemplate'];

export const CHANNEL_LABELS: Record<CampaignChannel, string> = {
  email: 'Correo',
  whatsapp: 'WhatsApp',
  both: 'WhatsApp y, si no tiene, correo',
};

export const channelsOf = (channel: CampaignChannel): ('email' | 'whatsapp')[] =>
  channel === 'both' ? ['whatsapp', 'email'] : [channel];

export const EMAIL_REASON_LABELS: Record<string, string> = {
  no_email: 'no tienen correo',
  no_consent: 'no aceptaron promociones por correo',
};

export const WA_REASON_LABELS: Record<string, string> = {
  not_connected: 'tu empresa aún no conecta WhatsApp',
  no_phone: 'no tienen celular',
  unsubscribed: 'pidieron no recibir promociones',
  no_consent: 'no aceptaron mensajes por WhatsApp',
};

export type Segment = CampanasSchemas['Segment'];

export type Campaign = CampanasSchemas['Campaign'];

export type Recipient = CampanasSchemas['Recipient'];

export type BookedAppointment = CampanasSchemas['BookedAppointment'];

export type CampaignDetail = CampanasSchemas['CampaignDetail'];

export type Group = CampanasSchemas['Group'];

export type Variable = CampanasSchemas['Variable'];

export type CampaignOptions = CampanasSchemas['CampaignOptions'];

export type Audience = CampanasSchemas['Audience'];

export type SegmentCount = CampanasSchemas['SegmentCount'];

export type CampaignList = CampanasSchemas['CampaignList'];

export type SegmentsList = CampanasSchemas['SegmentsList'];

export type CampaignGoal = CampanasSchemas['CampaignGoal'];

export type PersonResult = CampanasSchemas['PersonResult'];

export type RecipientPage = CampanasSchemas['RecipientPage'];

export type MessageQuote = CampanasSchemas['MessageQuote'];

export type QuotePair = CampanasSchemas['QuotePair'];

export type CampaignCost = CampanasSchemas['CampaignCost'];

export const COUPON_TOKEN = '[Cupón]';

export const CAMPAIGN_BADGES: Record<CampaignStatus, string> = {
  draft: 'bg-amber-50 text-amber-800',
  scheduled: 'bg-violet-50 text-violet-700',
  sending: 'bg-sky-50 text-sky-700',
  sent: 'bg-emerald-50 text-emerald-700',
  cancelled: 'bg-slate-100 text-slate-600',
  blocked: 'bg-rose-50 text-rose-700',
};

export const campaignTone = (c: Pick<Campaign, 'status' | 'results'>) => CAMPAIGN_BADGES[c.status === 'sent' && c.results?.pending ? 'sending' : c.status];

export const RECIPIENT_BADGES: Record<Recipient['state'], string> = {
  sent: 'bg-emerald-50 text-emerald-700',
  delivered: 'bg-emerald-50 text-emerald-700',
  read: 'bg-emerald-50 text-emerald-700',
  simulated: 'bg-brand-soft/25 text-brand-ink',
  pending: 'bg-sky-50 text-sky-700',
  failed: 'bg-rose-50 text-rose-700',
  skipped: 'bg-slate-100 text-slate-600',
};

export const EMAIL_NOTICE: Record<EmailState, string> = {
  none: 'bg-amber-50 text-amber-800 border-amber-200',
  simulated: 'bg-brand-soft/15 text-brand-ink border-brand-soft/50',
  ok: 'bg-emerald-50 text-emerald-800 border-emerald-200',
};
