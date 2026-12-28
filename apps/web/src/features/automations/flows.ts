import type { AutomatizacionesSchemas } from '@/types/panel';
import { unitMoney } from '@/features/wallet/wallet';

export type Flow = AutomatizacionesSchemas['AutomationFlow'];
export type FlowStep = AutomatizacionesSchemas['FlowStep'];
export type FlowOptions = AutomatizacionesSchemas['FlowOptions'];
export type FlowTrigger = AutomatizacionesSchemas['FlowTrigger'];
export type FlowConfig = AutomatizacionesSchemas['FlowConfig'];
export type FlowEstimate = AutomatizacionesSchemas['FlowEstimate'];
export type FlowStats = AutomatizacionesSchemas['FlowStats'];
export type CostPair = AutomatizacionesSchemas['CostPair'];
export type ConditionField = AutomatizacionesSchemas['ConditionField'];
export type CustomerCondition = AutomatizacionesSchemas['CustomerCondition'];
export type TeamTask = AutomatizacionesSchemas['TeamTask'];
export type StepType = FlowStep['type'];
export type WaitUnit = 'minutes' | 'hours' | 'days';

export const UNIT_MINUTES: Record<WaitUnit, number> = { minutes: 1, hours: 60, days: 1440 };

export const WAIT_UNITS: { value: WaitUnit; label: string }[] = [
  { value: 'minutes', label: 'minutos' },
  { value: 'hours', label: 'horas' },
  { value: 'days', label: 'días' },
];

export interface FlowWords {
  appointment: string;
  appointmentChange: string;
  promoHint: string;
  noticeHint: string;
  noWhatsApp: string;
  noWhatsAppStep: string;
  taskHint: string;
  taskPlaceholder: string;
  taskLength: number;
  person: string | null;
  business: boolean;
}

export const BUSINESS_WORDS: FlowWords = {
  appointment: 'la cita',
  appointmentChange: 'Si la cita cambia de hora, la espera se ajusta sola.',
  promoHint: 'Solo les llega a quienes aceptaron recibir promociones, y como máximo una al día.',
  noticeHint: 'Habla de su cita, su turno o su pago. Le llega aunque no acepte promociones y no lleva cupones.',
  noWhatsApp: 'Tu empresa aún no conecta WhatsApp. Se conecta en Configuración → Mensajes → WhatsApp.',
  noWhatsAppStep: 'Conecta el WhatsApp de tu empresa o cambia este mensaje a correo.',
  taskHint: 'La tarea se ve en el inicio de quien la tiene y en la ficha.',
  taskPlaceholder: 'Ej. Llamar para saber cómo le fue',
  taskLength: 160,
  person: null,
  business: true,
};

const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;

export const waitUnit = (minutes: number): WaitUnit => (minutes > 0 && minutes % 1440 === 0 ? 'days' : minutes > 0 && minutes % 60 === 0 ? 'hours' : 'minutes');

export const waitLabel = (minutes: number): string => {
  const unit = waitUnit(minutes);
  const amount = minutes / UNIT_MINUTES[unit];
  return unit === 'days' ? plural(amount, 'día', 'días') : unit === 'hours' ? plural(amount, 'hora', 'horas') : plural(amount, 'minuto', 'minutos');
};

export const FLOW_REPEATS = [
  { value: -1, label: 'Cada vez que pase' },
  { value: 0, label: 'Una sola vez por persona' },
  { value: 30, label: 'Como máximo una vez cada 30 días' },
  { value: 90, label: 'Como máximo una vez cada 90 días' },
  { value: 180, label: 'Como máximo una vez cada 6 meses' },
  { value: 300, label: 'Como máximo una vez cada 10 meses' },
  { value: 365, label: 'Como máximo una vez al año' },
];

export const repeatOptions = (days: number) =>
  FLOW_REPEATS.some((o) => o.value === days) ? FLOW_REPEATS : [...FLOW_REPEATS, { value: days, label: `Como máximo una vez cada ${plural(days, 'día', 'días')}` }];

export const conditionText = (condition: CustomerCondition | undefined, fields: ConditionField[]): string => {
  const field = fields.find((f) => f.key === condition?.field);
  if (!field || !condition) return 'Elige la condición';
  if (field.kind === 'boolean') return condition.value ? field.label : `No ${field.label.charAt(0).toLowerCase()}${field.label.slice(1)}`;
  const op = field.ops.find((o) => o.key === condition.op)?.label ?? '';
  const value = field.options.find((o) => o.key === condition.value)?.label ?? String(condition.value);
  return `${field.label} ${op} ${value}`;
};

export const emptyCondition = (fields: ConditionField[]): CustomerCondition => conditionFor(fields[0]);

export const conditionFor = (field: ConditionField | undefined): CustomerCondition => ({
  field: field?.key ?? '',
  op: field?.ops[0]?.key ?? 'is',
  value: field?.kind === 'boolean' ? true : '',
});

export const conditionReady = (condition: CustomerCondition): boolean => condition.field !== '' && condition.value !== '';

export const stepReady = (step: FlowStep, options: FlowOptions, words: FlowWords = BUSINESS_WORDS): string => {
  if (step.type !== 'send') return '';
  if (step.channel !== 'email') {
    if (!options.whatsapp) return words.noWhatsAppStep;
    if (!step.template?.name) return 'Elige una plantilla de WhatsApp aprobada por Meta.';
  }
  if (step.channel !== 'whatsapp' && (!step.subject?.trim() || !step.body?.replace(/<[^>]*>/g, '').trim())) return 'Escribe el asunto y el mensaje del correo.';
  return '';
};

export const describeStep = (step: FlowStep, options: FlowOptions, words: FlowWords = BUSINESS_WORDS): { title: string; detail: string } => {
  switch (step.type) {
    case 'wait':
      if (step.mode === 'appointment') {
        return { title: step.minutes === 0 ? `Esperar hasta la hora de ${words.appointment}` : `Esperar hasta ${waitLabel(step.minutes ?? 0)} ${step.direction === 'after' ? 'después' : 'antes'} de ${words.appointment}`, detail: words.appointmentChange };
      }
      return { title: `Esperar ${waitLabel(step.minutes ?? 0)}`, detail: '' };
    case 'send': {
      const channel = { email: 'por correo', whatsapp: 'por WhatsApp', both: 'por WhatsApp y, si no se puede, por correo' }[step.channel ?? 'email'];
      return {
        title: `Enviar ${step.purpose === 'notice' ? 'un aviso' : 'una promoción'} ${channel}`,
        detail: (step.channel !== 'email' && step.template?.name ? `Plantilla ${step.template.name}` : step.subject) || 'Falta escribir el mensaje',
      };
    }
    case 'stop_if':
      return { title: `Detener si ${(options.stops.find((s) => s.key === step.what)?.label ?? '').toLowerCase()}`, detail: 'Si ya pasó, la persona sale y no recibe lo que sigue.' };
    case 'only_if':
      return {
        title: 'Seguir solo si se cumple',
        detail: step.what === 'accepts_promos' ? 'Acepta recibir promociones' : step.what === 'rating_lte' ? `Calificó con ${step.value} ${step.value === 1 ? 'estrella' : 'estrellas'} o menos` : conditionText(step.condition, options.conditions),
      };
    case 'task': {
      const who = options.staff.find((s) => s.id === step.assigned_to)?.name;
      return { title: `Tarea: ${step.title || 'falta escribir qué hacer'}`, detail: `${who ? `Para ${who}` : 'Para cualquiera del equipo'} · plazo de ${waitLabel((step.due_hours ?? 24) * 60)}` };
    }
    case 'tag':
      return { title: `${step.action === 'remove' ? 'Quitar' : 'Poner'} la etiqueta «${options.tags.find((t) => t.id === step.tag_id)?.name ?? '—'}»`, detail: '' };
    default:
      return { title: 'Pasar a la siguiente persona', detail: 'Le ofrece el turno a quien sigue en la lista de espera.' };
  }
};

export const newStep = (type: StepType, trigger: FlowTrigger | undefined, options: FlowOptions): FlowStep => {
  switch (type) {
    case 'wait': return { type, mode: 'for', minutes: 1440 };
    case 'send': return { type, channel: 'email', purpose: trigger?.notice ? 'notice' : 'promo', subject: '', body: '', coupon_id: null, template: null };
    case 'stop_if': return { type, what: 'booked' };
    case 'only_if': return { type, what: 'condition', condition: emptyCondition(options.conditions) };
    case 'task': return { type, title: '', assigned_to: null, due_hours: 24 };
    case 'tag': return { type, action: 'add', tag_id: options.tags[0]?.id ?? '' };
    default: return { type };
  }
};

export const stepTypesFor = (options: FlowOptions, about: string | null) => options.step_types.filter((t) => t.key !== 'next' || about === 'slot');

export const move = <T,>(list: T[], from: number, to: number): T[] => {
  if (to < 0 || to >= list.length) return list;
  const next = [...list];
  const [item] = next.splice(from, 1);
  next.splice(to, 0, item);
  return next;
};

export const defaultConfig = (trigger: FlowTrigger | undefined): FlowConfig => ({
  ...(trigger?.field ? { [trigger.field.key]: trigger.field.default } : {}),
  ...(trigger?.field?.unit ? { unit: 'days' as const } : {}),
  ...(trigger?.needs === 'services' ? { service_ids: [] } : {}),
});

export const costText = (cost: CostPair | null | undefined): string => {
  const parts = [
    cost?.whatsapp ? `${unitMoney(cost.whatsapp, 'PEN')} de WhatsApp` : '',
    cost?.email && Number(cost.email) > 0 ? `${unitMoney(cost.email, 'PEN')} de correo` : '',
  ].filter(Boolean);
  return parts.join(' · ');
};
