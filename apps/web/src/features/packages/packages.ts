import { MONTHS_SHORT as MONTHS } from '@/lib/dates';
import type { PaquetesSchemas, VentasSchemas } from '@/types/panel';
export type BookingMode = PaquetesSchemas['BookingMode'];
export type Frequency = PaquetesSchemas['Frequency'];
export type ProfessionalMode = PaquetesSchemas['ProfessionalMode'];
export type LatePolicy = PaquetesSchemas['LatePolicy'];
export type RefundPolicy = PaquetesSchemas['RefundPolicy'];
export type PackageStatus = PaquetesSchemas['PackageStatus'];

export type CustomDay = PaquetesSchemas['CustomDay'];

export type Conditions = PaquetesSchemas['Conditions'];

export type PlanItem = PaquetesSchemas['PlanItem'];

export type PackagePlan = PaquetesSchemas['PackagePlan'];

export type PackageItem = PaquetesSchemas['PackageItem'];

export type CustomerPackage = PaquetesSchemas['CustomerPackage'];

export type Option = PaquetesSchemas['Option'];

export type PackageOptions = PaquetesSchemas['PackageOptions'];

export type PackagesBoardData = PaquetesSchemas['PackagesBoardData'];

export type PackageUsage = PaquetesSchemas['PackageUsage'];

export type PackageAppointment = PaquetesSchemas['PackageAppointment'];

export type PackageEvent = PaquetesSchemas['PackageEvent'];

export type RefundQuote = PaquetesSchemas['RefundQuote'];

export type PackageDetailData = PaquetesSchemas['PackageDetailData'];

export type SlotInput = VentasSchemas['SlotInput'];

export type CheckedSlot = PaquetesSchemas['CheckedSlot'];

export type SchedulePreview = PaquetesSchemas['SchedulePreview'];

export type FreeTimes = PaquetesSchemas['FreeTimes'];

export type ScheduleDetails = VentasSchemas['ScheduleDetails'];

export const STATUS_BADGES: Record<PackageStatus, string> = {
  active: 'bg-emerald-50 text-emerald-700',
  consumed: 'bg-slate-100 text-slate-600',
  expired: 'bg-amber-50 text-amber-700',
  cancelled: 'bg-rose-50 text-rose-700',
};

export const WEEKDAYS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
export const WEEKDAYS_SHORT = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];


export const hour12 = (time: string | null | undefined): string => {
  if (!time) return '';
  const [h, m] = time.split(':').map(Number);
  return `${h % 12 || 12}:${String(m).padStart(2, '0')} ${h < 12 ? 'a. m.' : 'p. m.'}`;
};

export const dayLabel = (date: string): string => {
  const [y, m, d] = date.slice(0, 10).split('-').map(Number);
  const day = new Date(y, m - 1, d);
  return `${WEEKDAYS[day.getDay()]} ${d} ${MONTHS[m - 1]}`;
};

export const shortDate = (iso: string): string => {
  const date = new Date(iso);
  return `${date.getDate()} ${MONTHS[date.getMonth()]} ${date.getFullYear()}`;
};

export const sessionsLabel = (count: number): string => (count === 1 ? '1 sesión' : `${count} sesiones`);

export const daysLeftLabel = (pkg: Pick<CustomerPackage, 'status' | 'days_left' | 'expires_at'>): string => {
  if (pkg.status === 'expired') return `Venció el ${shortDate(pkg.expires_at)}`;
  if (pkg.status !== 'active') return `${new Date(pkg.expires_at) < new Date() ? 'Valía' : 'Válido'} hasta el ${shortDate(pkg.expires_at)}`;
  if (pkg.days_left <= 0) return 'Vence hoy';
  if (pkg.days_left === 1) return 'Vence mañana';
  return `Vence en ${pkg.days_left} ${pkg.days_left === 1 ? 'día' : 'días'}`;
};

export const FREQUENCY_HINTS: Record<Frequency, string> = {
  weekly: 'Ej. todos los martes a la misma hora',
  twice_weekly: 'Ej. martes y viernes, o lunes y jueves',
  biweekly: 'Ej. un sábado sí y otro no',
  monthly: 'Ej. el mismo día de cada mes',
  custom: 'Eliges los días de la semana y la hora de cada uno',
};

export const MODE_HINTS: Record<BookingMode, string> = {
  free: 'Ej. 5 sesiones: el cliente reserva cada una cuando quiere',
  scheduled: 'Ej. 10 terapias martes y jueves: se agendan todas al venderlo',
};

export const PROFESSIONAL_HINTS: Record<ProfessionalMode, string> = {
  chosen: 'El cliente sigue con la misma persona en todas las sesiones',
  any: 'Cada sesión la atiende quien esté libre ese día',
};

export const LATE_HINTS: Record<LatePolicy, string> = {
  lose: 'Si avisa a tiempo se reprograma; si avisa tarde o no llega, la sesión se pierde',
  reschedule: 'La sesión no se pierde nunca: se vuelve a agendar',
};

export const REFUND_HINTS: Record<RefundPolicy, string> = {
  none: 'Ej. una promoción: si se arrepiente, no se devuelve dinero',
  unused_normal: 'Ej. pagó S/ 450 por 10 (S/ 60 c/u sueltas), usó 3: se devuelven S/ 270',
  unused_package: 'Ej. pagó S/ 450 por 10, usó 3: se devuelven S/ 315',
};

export const sessionsPerWeek = (frequency: Frequency, customDays: CustomDay[], repeatWeeks: number): number => {
  switch (frequency) {
    case 'twice_weekly': return 2;
    case 'biweekly': return 0.5;
    case 'monthly': return 12 / 52;
    case 'custom': return Math.max(1, customDays.length) / Math.max(1, repeatWeeks);
    default: return 1;
  }
};
