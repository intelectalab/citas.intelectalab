import type { ServiciosSchemas } from '@/types/panel';

export type OffPeakPrice = ServiciosSchemas['OffPeakPrice'];
export type OffPeakPricesData = ServiciosSchemas['OffPeakPricesData'];
export type QuietHour = ServiciosSchemas['QuietHour'];

export const WEEK: { value: number; name: string; short: string }[] = [
  { value: 1, name: 'Lunes', short: 'Lun' },
  { value: 2, name: 'Martes', short: 'Mar' },
  { value: 3, name: 'Miércoles', short: 'Mié' },
  { value: 4, name: 'Jueves', short: 'Jue' },
  { value: 5, name: 'Viernes', short: 'Vie' },
  { value: 6, name: 'Sábado', short: 'Sáb' },
  { value: 0, name: 'Domingo', short: 'Dom' },
];

export const dayName = (day: number) => WEEK.find((item) => item.value === day)?.name ?? '';

export const daysText = (days: number[]): string => {
  const names = WEEK.filter((item) => days.includes(item.value)).map((item) => item.name);
  if (names.length === 7) return 'Todos los días';
  if (names.length <= 1) return names[0] ?? '';
  const text = `${names.slice(0, -1).join(', ')} y ${names[names.length - 1]}`;
  return text.charAt(0) + text.slice(1).toLowerCase();
};
