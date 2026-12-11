import type { SedesSchemas } from '@/types/panel';
export type HourRange = SedesSchemas['HourRange'];

export type BranchHoursMap = SedesSchemas['BranchHoursMap'];

export type Branch = SedesSchemas['Branch'];

export type BranchProfessional = SedesSchemas['BranchProfessional'];

export type Room = SedesSchemas['Room'];

export type BranchDetailData = SedesSchemas['BranchDetailData'];

export type BranchList = SedesSchemas['BranchList'];

export const WEEK: { weekday: number; label: string; short: string }[] = [
  { weekday: 1, label: 'Lunes', short: 'Lun' },
  { weekday: 2, label: 'Martes', short: 'Mar' },
  { weekday: 3, label: 'Miércoles', short: 'Mié' },
  { weekday: 4, label: 'Jueves', short: 'Jue' },
  { weekday: 5, label: 'Viernes', short: 'Vie' },
  { weekday: 6, label: 'Sábado', short: 'Sáb' },
  { weekday: 0, label: 'Domingo', short: 'Dom' },
];

export const TIMEZONES: { value: string; label: string }[] = [
  { value: 'America/Lima', label: 'Perú (Lima)' },
  { value: 'America/Bogota', label: 'Colombia (Bogotá)' },
  { value: 'America/Guayaquil', label: 'Ecuador (Guayaquil)' },
  { value: 'America/La_Paz', label: 'Bolivia (La Paz)' },
  { value: 'America/Santiago', label: 'Chile (Santiago)' },
  { value: 'America/Argentina/Buenos_Aires', label: 'Argentina (Buenos Aires)' },
  { value: 'America/Mexico_City', label: 'México (Ciudad de México)' },
];

export const ROOM_KINDS: Record<Room['kind'], string> = { room: 'Sala', equipment: 'Equipo' };

export const rangesLabel = (ranges: HourRange[]): string => ranges.map((r) => `${r.opens} a ${r.closes}`).join(' y ');

export const todayLabel = (branch: Pick<Branch, 'today'>): string =>
  branch.today === null ? 'Sin horario definido' : branch.today.length === 0 ? 'Hoy no abre' : rangesLabel(branch.today);

export const addressLabel = (branch: Pick<Branch, 'address' | 'district'>): string =>
  [branch.address, branch.district].filter(Boolean).join(', ');
