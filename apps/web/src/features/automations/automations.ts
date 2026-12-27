import type { AutomatizacionesSchemas } from '@/types/panel';
export type AutomationKey = AutomatizacionesSchemas['AutomationKey'];

export type AutomationChannel = AutomatizacionesSchemas['AutomationChannel'];

export const CHANNEL_OPTIONS: { value: AutomationChannel; label: string }[] = [
  { value: 'email', label: 'Correo' },
  { value: 'whatsapp', label: 'WhatsApp (si no se puede, por correo)' },
  { value: 'both', label: 'Correo y WhatsApp' },
];

export const channelLabel = (channel: AutomationChannel | undefined, bySteps = false) => ({ email: 'Correo', whatsapp: 'WhatsApp', both: bySteps ? 'WhatsApp o correo' : 'Correo y WhatsApp' }[channel ?? 'email']);

export type Automation = AutomatizacionesSchemas['Automation'];

export type AutomationItem = AutomatizacionesSchemas['AutomationItem'];

export type AutomationType = AutomatizacionesSchemas['AutomationType'];

export const ORIGIN_BADGES: Record<AutomationItem['origin'], string> = {
  message: 'bg-sky-50 text-sky-700',
  survey: 'bg-violet-50 text-violet-700',
  base: 'bg-amber-50 text-amber-800',
  custom: 'bg-slate-100 text-slate-600',
};

export type AutomationsPayload = AutomatizacionesSchemas['AutomationsPayload'];

export type AutomationRun = AutomatizacionesSchemas['AutomationRun'];

export const RUN_BADGES: Record<AutomationRun['result'], string> = {
  sent: 'bg-emerald-50 text-emerald-700',
  skipped: 'bg-slate-100 text-slate-600',
  failed: 'bg-rose-50 text-rose-700',
  retrying: 'bg-amber-50 text-amber-700',
};

export const REPEAT_OPTIONS = [
  { value: 0, label: 'Una sola vez por cliente' },
  { value: 30, label: 'Como máximo una vez cada 30 días' },
  { value: 90, label: 'Como máximo una vez cada 90 días' },
  { value: 180, label: 'Como máximo una vez cada 6 meses' },
  { value: 365, label: 'Como máximo una vez al año' },
];

export const repeatLabel = (days: number) => REPEAT_OPTIONS.find((o) => o.value === days)?.label ?? `Como máximo una vez cada ${days} ${days === 1 ? 'día' : 'días'}`;

export const delayLabel = (minutes: number) => {
  if (minutes <= 0) return 'Apenas pasa';
  if (minutes % 1440 === 0) return `${minutes / 1440} ${minutes === 1440 ? 'día' : 'días'} después`;
  if (minutes % 60 === 0) return `${minutes / 60} ${minutes === 60 ? 'hora' : 'horas'} después`;
  return `${minutes} min después`;
};

export const timingLabel = (a: Automation) => (a.daily ? `A las ${a.send_time ?? '09:00'}` : delayLabel(a.delay_minutes));
