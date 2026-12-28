import { todayISO } from '@/features/appointments/appointments';
import { conditionReady, type ConditionField, type CustomerCondition, type FlowOptions, type FlowStep, type FlowTrigger, type FlowWords } from '@/features/automations/flows';
import { localParts } from '@/features/campaigns/wizard';
import { templateNameValid } from '@/features/messages/components/WhatsAppTemplateFields';
import { unitMoney } from '@/features/wallet/wallet';
import type { ConsolaBandejaSchemas } from '@/types/panel';

export type PlatformCampaign = ConsolaBandejaSchemas['PlatformCampaign'];
export type PlatformCampaigns = ConsolaBandejaSchemas['PlatformCampaigns'];
export type PlatformCampaignOptions = ConsolaBandejaSchemas['PlatformCampaignOptions'];
export type PlatformGoal = ConsolaBandejaSchemas['PlatformGoal'];
export type PlatformAudience = ConsolaBandejaSchemas['PlatformAudience'];
export type CampaignRecipient = ConsolaBandejaSchemas['CampaignRecipient'];
export type CampaignRecipients = ConsolaBandejaSchemas['CampaignRecipients'];
export type PlatformAutomation = ConsolaBandejaSchemas['PlatformAutomation'];
export type PlatformAutomations = ConsolaBandejaSchemas['PlatformAutomations'];
export type PlatformAutomationOptions = ConsolaBandejaSchemas['PlatformAutomationOptions'];
export type AutomationEstimate = ConsolaBandejaSchemas['AutomationEstimate'];
export type Channel = PlatformCampaign['channel'];

export const CAMPAIGNS = '/admin/campaigns';
export const AUTOMATIONS = '/admin/automations';

export const CHANNELS: Record<Channel, string> = { email: 'Correo', whatsapp: 'WhatsApp' };

export const CAMPAIGN_TONES: Record<PlatformCampaign['status'], string> = {
  draft: 'bg-slate-100 text-slate-600',
  scheduled: 'bg-violet-50 text-violet-700',
  sending: 'bg-sky-50 text-sky-700',
  sent: 'bg-emerald-50 text-emerald-700',
  cancelled: 'bg-slate-100 text-slate-600',
  blocked: 'bg-amber-50 text-amber-800',
};

export const people = (n: number) => `${n} ${n === 1 ? 'persona' : 'personas'}`;

export interface CampaignDraft {
  name: string;
  goal: string;
  group: string;
  conditions: CustomerCondition[];
  recentDays: number;
  channel: Channel;
  subject: string;
  body: string;
  template: string;
  language: string;
  params: string[];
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

export const goalTitle = (goal: PlatformGoal): string =>
  `${goal.key === 'custom' ? 'Campaña' : goal.label} · ${new Date().toLocaleDateString('es-PE', { day: 'numeric', month: 'long' })}`;

export const blankDraft = (options: PlatformCampaignOptions, goal?: PlatformGoal): CampaignDraft => ({
  name: goal ? goalTitle(goal) : '',
  goal: goal?.key ?? '',
  group: goal?.group ?? options.groups[0]?.key ?? '',
  conditions: goal?.conditions ?? [],
  recentDays: options.recent_days[0] ?? 7,
  channel: options.channels.whatsapp && !options.channels.email ? 'whatsapp' : 'email',
  subject: '', body: '', template: '', language: 'es', params: ['Nombre'],
  testing: false, subjectB: '', bodyB: '', templateB: '', languageB: 'es', paramsB: ['Nombre'],
  when: 'now', date: todayISO(), time: `${String(Math.max(options.hours.from, 10)).padStart(2, '0')}:00`,
});

export const draftOf = (campaign: PlatformCampaign, options: PlatformCampaignOptions): CampaignDraft => {
  const base = blankDraft(options);
  const at = campaign.scheduled_at ? localParts(campaign.scheduled_at) : null;
  const b = campaign.variant_b;
  return {
    ...base,
    name: campaign.name,
    goal: campaign.goal ?? 'custom',
    group: campaign.group,
    conditions: campaign.conditions,
    recentDays: campaign.recent_days,
    channel: campaign.channel,
    subject: campaign.subject ?? '',
    body: campaign.body ?? '',
    template: campaign.whatsapp?.name ?? '',
    language: campaign.whatsapp?.language ?? 'es',
    params: campaign.whatsapp?.params ?? base.params,
    testing: Boolean(b),
    subjectB: b?.subject ?? '',
    bodyB: b?.body ?? '',
    templateB: b?.whatsapp?.name ?? '',
    languageB: b?.whatsapp?.language ?? 'es',
    paramsB: b?.whatsapp?.params ?? base.paramsB,
    when: at ? 'later' : 'now',
    date: at?.date ?? base.date,
    time: at?.time ?? base.time,
  };
};

const filled = (html: string) => html.replace(/<[^>]*>/g, '').trim() !== '';

export const audienceOf = (draft: CampaignDraft) => ({ group: draft.group, conditions: draft.conditions.filter(conditionReady), channel: draft.channel, recent_days: draft.recentDays });

export const payloadOf = (draft: CampaignDraft) => {
  const email = draft.channel === 'email';
  const b = email
    ? { ...(draft.subjectB.trim() ? { subject: draft.subjectB.trim() } : {}), ...(filled(draft.bodyB) ? { body: draft.bodyB } : {}) }
    : draft.templateB.trim() ? { whatsapp: { name: draft.templateB.trim(), language: draft.languageB.trim() || 'es', params: draft.paramsB } } : {};
  return {
    ...audienceOf(draft),
    name: draft.name.trim(),
    goal: draft.goal || null,
    subject: email ? draft.subject.trim() : null,
    body: email ? draft.body : null,
    whatsapp: !email && draft.template.trim() ? { name: draft.template.trim(), language: draft.language.trim() || 'es', params: draft.params } : null,
    variant_b: draft.testing && Object.keys(b).length > 0 ? b : null,
  };
};

export const problemAt = (step: number, draft: CampaignDraft, options: PlatformCampaignOptions, now = new Date()): string => {
  const email = draft.channel === 'email';
  if (step === 0) return !draft.goal ? 'Elige para qué es la campaña.' : !draft.name.trim() ? 'Ponle un nombre a la campaña.' : '';
  if (step === 1) return !draft.group ? 'Elige a quién le escribes.' : draft.conditions.some((c) => !conditionReady(c)) ? 'Completa las condiciones o quita la que no uses.' : '';
  if (step === 2) {
    if (email && (!draft.subject.trim() || !filled(draft.body))) return 'Escribe el asunto y el mensaje del correo.';
    if (!email && !templateNameValid(draft.template)) return 'Elige la plantilla de WhatsApp aprobada por Meta.';
    if (draft.testing && (email ? !draft.subjectB.trim() && !filled(draft.bodyB) : !templateNameValid(draft.templateB))) return 'Escribe qué cambia en la versión B, o apaga la prueba.';
  }
  if (step === 3 && draft.when === 'later') {
    if (!draft.date || !draft.time) return 'Elige el día y la hora.';
    const hour = Number(draft.time.slice(0, 2));
    if (hour < options.hours.from || hour >= options.hours.until) return `Las campañas salen de ${options.hours.from}:00 a ${options.hours.until}:00. Elige una hora de ese horario.`;
    if (new Date(`${draft.date}T${draft.time}`) <= now) return 'Esa hora ya pasó: elige otra.';
  }
  return '';
};

export const scheduledAt = (draft: CampaignDraft): string | null => (draft.when === 'later' ? new Date(`${draft.date}T${draft.time}`).toISOString() : null);

export const costLine = (audience: PlatformAudience): string => {
  const { cost } = audience;
  if (!cost.known) return 'Todavía no hay precio cargado para este mensaje';
  if (Number(cost.total) === 0) return 'Sin costo por mensaje';
  return `${unitMoney(cost.total, cost.currency)} (${audience.eligible} × ${unitMoney(cost.unit, cost.currency)})`;
};

export const variablesFor = (options: { variables: PlatformCampaignOptions['variables'] }, about: 'lead' | 'tenant') => options.variables[about];

export const CONSOLE_WORDS: FlowWords = {
  appointment: 'la demostración',
  appointmentChange: 'Si la demostración cambia de hora, la espera se ajusta sola.',
  promoHint: 'Solo les llega a quienes aceptaron recibir promociones, y como máximo una por semana.',
  noticeHint: 'Habla de su prueba, su plan, su saldo o su demostración. Le llega aunque no acepte promociones.',
  noWhatsApp: 'El WhatsApp de la plataforma no está encendido. Se conecta desde Configuración.',
  noWhatsAppStep: 'Enciende el WhatsApp de la plataforma o cambia este mensaje a correo.',
  taskHint: 'La tarea queda en la ficha del interesado y en el inicio de quien la tiene.',
  taskPlaceholder: 'Ej. Llamar para saber si tiene dudas',
  taskLength: 80,
  person: 'persona',
  business: false,
};

export const aboutOf = (trigger: { key: string; about: string } | undefined): string => (trigger?.key === 'demo_scheduled' ? 'appointment' : trigger?.about ?? 'tenant');

export const flowOptionsFor = (options: PlatformAutomationOptions, key: string): { options: FlowOptions; trigger: FlowTrigger | undefined } => {
  const found = options.triggers.find((t) => t.key === key);
  const about = found?.about ?? 'tenant';
  const trigger: FlowTrigger | undefined = found && { key: found.key, label: found.label, when: '', type: 'cobros', about: aboutOf(found), notice: found.notice, repeat: 0, needs: null, field: null };
  return {
    trigger,
    options: {
      triggers: trigger ? [trigger] : [],
      step_types: options.step_types,
      stops: options.stops.filter((stop) => !found || found.stops.includes(stop.key)).map((stop) => ({ ...stop, about: null })),
      conditions: options.conditions[about] as ConditionField[],
      variables: { [key]: options.variables[about] },
      services: [], tags: [], coupons: [],
      staff: options.team,
      templates: options.templates,
      whatsapp: options.whatsapp,
      email: options.email,
      hours: options.hours,
      max_steps: options.max_steps,
      max_custom: 0,
      inactive_days: 0,
    },
  };
};

export const firstStop = (options: FlowOptions, step: FlowStep): FlowStep => (step.type === 'stop_if' ? { ...step, what: options.stops[0]?.key ?? '' } : step);
