import { formatDate } from '@/features/appointments/appointments';

import type { ListaEsperaSchemas } from '@/types/panel';
export type WaitlistStatus = ListaEsperaSchemas['WaitlistStatus'];

export type WaitlistEntry = ListaEsperaSchemas['WaitlistEntry'];

export type WaitlistSlotDay = ListaEsperaSchemas['WaitlistSlotDay'];

export const WAITLIST_STATUS_STYLES: Record<WaitlistStatus, string> = {
  waiting: 'bg-amber-50 text-amber-700',
  notified: 'bg-sky-50 text-sky-700',
  booked: 'bg-violet-50 text-violet-600',
  expired: 'bg-rose-50 text-rose-700',
  cancelled: 'bg-slate-100 text-slate-500',
};

export const TIME_PRESETS: { id: string; label: string; from: string; to: string }[] = [
  { id: 'any', label: 'Cualquier hora', from: '', to: '' },
  { id: 'morning', label: 'Mañana', from: '08:00', to: '12:00' },
  { id: 'afternoon', label: 'Tarde', from: '12:00', to: '18:00' },
  { id: 'evening', label: 'Noche', from: '18:00', to: '22:00' },
];

const shortDate = (date: string) => formatDate(date, { day: 'numeric', month: 'short' });

export const dateRangeLabel = (entry: Pick<WaitlistEntry, 'date_from' | 'date_to'>): string => {
  if (!entry.date_to) return `Desde el ${shortDate(entry.date_from)}`;
  if (entry.date_to === entry.date_from) return `Solo el ${shortDate(entry.date_from)}`;
  return `Del ${shortDate(entry.date_from)} al ${shortDate(entry.date_to)}`;
};

export type WaitlistWindow = { day: number; from: string | null; to: string | null };

export const WEEK_DAYS: [number, string][] = [[1, 'Lunes'], [2, 'Martes'], [3, 'Miércoles'], [4, 'Jueves'], [5, 'Viernes'], [6, 'Sábado'], [0, 'Domingo']];

const windowLabel = (w: WaitlistWindow): string => {
  const day = WEEK_DAYS.find(([d]) => d === w.day)?.[1] ?? '';
  const preset = TIME_PRESETS.find((p) => (p.from || null) === w.from && (p.to || null) === w.to);
  const hours = !w.from && !w.to ? '' : preset ? ` ${preset.label.toLowerCase()}` : w.from && w.to ? ` de ${w.from} a ${w.to}` : w.from ? ` desde las ${w.from}` : ` hasta las ${w.to}`;
  return `${day}${hours}`;
};

export const timeRangeLabel = (entry: Pick<WaitlistEntry, 'time_from' | 'time_to'> & { windows?: WaitlistWindow[] }): string => {
  if (entry.windows && entry.windows.length > 0) return entry.windows.map(windowLabel).join(' · ');
  if (!entry.time_from && !entry.time_to) return 'Cualquier hora';
  const preset = TIME_PRESETS.find((p) => p.from === entry.time_from && p.to === entry.time_to);
  if (preset) return `${preset.label} (${preset.from} a ${preset.to})`;
  if (entry.time_from && entry.time_to) return `De ${entry.time_from} a ${entry.time_to}`;
  return entry.time_from ? `Desde las ${entry.time_from}` : `Hasta las ${entry.time_to}`;
};

export const waitingLabel = (days: number): string => (days <= 0 ? 'Desde hoy' : days === 1 ? 'Hace 1 día' : `Hace ${days} días`);
