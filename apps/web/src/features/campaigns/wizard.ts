import { todayISO } from '@/features/appointments/appointments';
import { conditionReady, type CustomerCondition } from '@/features/automations/flows';
import { templateNameValid } from '@/features/messages/components/WhatsAppTemplateFields';
import { COUPON_TOKEN, channelsOf, type Audience, type Campaign, type CampaignChannel, type CampaignGoal, type CampaignOptions, type MessageQuote } from './campaigns';

export interface WizardDraft {
  name: string;
  goal: string;
  group: string;
  serviceId: string;
  branchId: string;
  tagId: string;
  onlyBranch: boolean;
  conditions: CustomerCondition[];
  recentDays: number;
  hasNext: boolean;
  channel: CampaignChannel;
  template: string;
  language: string;
  params: string[];
  subject: string;
  body: string;
  image: { path: string; url: string } | null;
  buttonText: string;
  buttonUrl: string;
  couponId: string;
  testing: boolean;
  subjectB: string;
  bodyB: string;
  templateB: string;
  languageB: string;
  paramsB: string[];
  when: 'now' | 'later';
  date: string;
  time: string;
}

export const WIZARD_STEPS = ['Objetivo', 'A quién', 'Mensaje', 'Cuándo', 'Revisar'] as const;

const pad = (n: number) => String(n).padStart(2, '0');

export const localParts = (iso: string) => {
  const date = new Date(iso);
  return { date: `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`, time: `${pad(date.getHours())}:${pad(date.getMinutes())}` };
};

export const emptyDraft = (options: CampaignOptions): WizardDraft => ({
  name: '', goal: '', group: 'all', serviceId: '', branchId: '', tagId: '', onlyBranch: true, conditions: [], recentDays: options.exclusions.recent_days, hasNext: options.exclusions.has_next,
  channel: options.whatsapp.state === 'ok' && options.email.state === 'none' ? 'whatsapp' : 'email', template: '', language: 'es', params: ['Nombre'], subject: '', body: 'Hola [Nombre]:\n\n\n\n[Empresa]', image: null, buttonText: '', buttonUrl: '', couponId: '',
  testing: false, subjectB: '', bodyB: '', templateB: '', languageB: 'es', paramsB: ['Nombre'], when: 'now', date: todayISO(), time: options.best_hour?.hour ?? '10:00',
});

export const draftFrom = (campaign: Campaign, options: CampaignOptions): WizardDraft => {
  const at = campaign.scheduled_at ? localParts(campaign.scheduled_at) : null;
  const base = emptyDraft(options);
  const b = campaign.variant_b;
  return {
    ...base,
    name: campaign.name,
    goal: campaign.goal ?? 'custom',
    group: campaign.segment.group,
    serviceId: campaign.segment.service_id ?? '',
    branchId: campaign.segment.branch_id ?? '',
    tagId: campaign.segment.tag_id ?? '',
    onlyBranch: Boolean(campaign.segment.only_branch),
    conditions: campaign.conditions,
    recentDays: campaign.exclusions.recent_days,
    hasNext: campaign.exclusions.has_next,
    channel: campaign.channel,
    template: campaign.whatsapp?.template ?? '',
    language: campaign.whatsapp?.language ?? 'es',
    params: campaign.whatsapp?.params ?? ['Nombre'],
    subject: campaign.subject,
    body: campaign.body || base.body,
    image: campaign.image,
    buttonText: campaign.button?.text ?? '',
    buttonUrl: campaign.button?.url ?? '',
    couponId: campaign.coupon?.id ?? '',
    testing: b !== null,
    subjectB: b?.subject ?? '',
    bodyB: b?.body ?? '',
    templateB: b?.whatsapp?.template ?? '',
    languageB: b?.whatsapp?.language ?? 'es',
    paramsB: b?.whatsapp?.params ?? ['Nombre'],
    when: at ? 'later' : 'now',
    date: at?.date ?? base.date,
    time: at?.time ?? base.time,
  };
};

export const goalName = (goal: CampaignGoal): string =>
  `${goal.key === 'custom' ? 'Campaña' : goal.label} · ${new Date().toLocaleDateString('es-PE', { day: 'numeric', month: 'long' })}`;

const filled = (html: string) => html.replace(/<[^>]*>/g, '').trim() !== '';

export const audiencePayload = (draft: WizardDraft, options: CampaignOptions) => {
  const needs = options.groups.find((g) => g.key === draft.group)?.needs;
  return {
    group: draft.group,
    service_id: needs === 'service' ? draft.serviceId || null : null,
    branch_id: needs === 'branch' ? draft.branchId || null : null,
    tag_id: needs === 'tag' ? draft.tagId || null : null,
    only_branch: draft.onlyBranch,
    conditions: draft.conditions.filter(conditionReady),
    exclusions: { recent_days: draft.recentDays, has_next: draft.hasNext },
    channel: draft.channel,
  };
};

export const groupReady = (draft: WizardDraft, options: CampaignOptions): boolean => {
  const needs = options.groups.find((g) => g.key === draft.group)?.needs;
  return (needs !== 'service' || draft.serviceId !== '') && (needs !== 'branch' || draft.branchId !== '') && (needs !== 'tag' || draft.tagId !== '');
};

export const messagePayload = (draft: WizardDraft) => {
  const email = channelsOf(draft.channel).includes('email');
  const whatsapp = channelsOf(draft.channel).includes('whatsapp');
  const button = email && draft.buttonText.trim() !== '' && draft.buttonUrl.trim() !== '';
  return {
    channel: draft.channel,
    coupon_id: draft.couponId || null,
    subject: email ? draft.subject.trim() : null,
    body: email ? draft.body.trim() : null,
    image_path: email ? draft.image?.path ?? null : null,
    button_text: button ? draft.buttonText.trim() : null,
    button_url: button ? draft.buttonUrl.trim() : null,
    ...(whatsapp ? { wa_template: draft.template.trim() || null, wa_language: draft.language.trim() || 'es', wa_params: draft.template.trim() ? draft.params : [] } : {}),
    variant_b: draft.testing ? {
      ...(email ? { subject: draft.subjectB.trim() || null, body: filled(draft.bodyB) ? draft.bodyB : null } : {}),
      ...(whatsapp && draft.templateB.trim() ? { wa_template: draft.templateB.trim(), wa_language: draft.languageB.trim() || 'es', wa_params: draft.paramsB } : {}),
    } : null,
  };
};

export const campaignPayload = (draft: WizardDraft, options: CampaignOptions, send: 'draft' | 'now' | 'scheduled', expected?: string) => ({
  name: draft.name.trim(),
  goal: draft.goal || null,
  ...audiencePayload(draft, options),
  ...messagePayload(draft),
  send,
  scheduled_at: draft.when === 'later' && draft.date && draft.time ? `${draft.date}T${draft.time}` : null,
  ...(expected !== undefined ? { expected_total: expected } : {}),
});

export const stepProblem = (step: number, draft: WizardDraft, options: CampaignOptions): string => {
  const email = channelsOf(draft.channel).includes('email');
  const whatsapp = channelsOf(draft.channel).includes('whatsapp');
  if (step === 0) return draft.goal === '' ? 'Elige para qué es la campaña.' : draft.name.trim() === '' ? 'Ponle un nombre a la campaña.' : '';
  if (step === 1) return !groupReady(draft, options) ? 'Completa el grupo.' : draft.conditions.some((c) => !conditionReady(c)) ? 'Completa las condiciones o quita la que no uses.' : '';
  if (step === 2) {
    if (whatsapp && !templateNameValid(draft.template)) return 'Elige la plantilla de WhatsApp aprobada por Meta.';
    if (email && (draft.subject.trim() === '' || !filled(draft.body))) return 'Escribe el asunto y el mensaje del correo.';
    if (email && (draft.buttonText.trim() === '') !== (draft.buttonUrl.trim() === '')) return 'Completa el texto y la dirección del botón, o deja los dos vacíos.';
    if (email && draft.buttonUrl.trim() !== '' && !/^https?:\/\/\S+$/i.test(draft.buttonUrl.trim())) return 'La dirección del botón debe empezar con https://.';
    const text = `${email ? draft.subject + draft.body : ''}${whatsapp && draft.params.includes('Cupón') ? COUPON_TOKEN : ''}${draft.testing && email ? draft.subjectB + draft.bodyB : ''}`;
    if (!draft.couponId && text.includes(COUPON_TOKEN)) return `El mensaje usa el dato ${COUPON_TOKEN}, pero no elegiste un cupón.`;
    if (draft.testing && !(email && (draft.subjectB.trim() !== '' || filled(draft.bodyB))) && !(whatsapp && templateNameValid(draft.templateB))) return 'Escribe qué cambia en la versión B, o apaga la prueba.';
  }
  if (step === 3 && draft.when === 'later') {
    if (!draft.date || !draft.time) return 'Elige el día y la hora.';
    const minutes = Number(draft.time.slice(0, 2)) * 60 + Number(draft.time.slice(3, 5));
    if (minutes < options.hours.from * 60 || minutes >= options.hours.until * 60) return `Las promociones salen de ${options.hours.from}:00 a ${options.hours.until}:00. Elige una hora de ese horario.`;
  }
  return '';
};

export const excludedRows = (audience: Audience, options: CampaignOptions, recentDays: number): { key: string; label: string; count: number }[] => [
  { key: 'no_consent', label: 'No aceptan recibir promociones', count: audience.excluded.no_consent },
  { key: 'no_contact', label: 'No tienen por dónde recibirla', count: audience.excluded.no_contact },
  { key: 'recent', label: `Recibieron otra promoción en los últimos ${recentDays || options.exclusions.recent_days} días`, count: audience.excluded.recent },
  { key: 'has_next', label: 'Ya tienen una próxima cita', count: audience.excluded.has_next },
].filter((row) => row.count > 0);

export const pays = (quote: MessageQuote | null | undefined): boolean => quote?.billing === 'wallet' && Number(quote.total) > 0;
