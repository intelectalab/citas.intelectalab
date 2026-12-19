import type { AccesosSchemas } from '@/types/panel';
export type AuditChange = AccesosSchemas['AuditChange'];

export type AuditRow = AccesosSchemas['AuditRow'];

export const ACTOR_TYPES: Record<AuditRow['actor']['type'], string> = {
  platform: 'Equipo de la plataforma',
  staff: 'Personal de la empresa',
  customer: 'Cliente',
  system: 'El sistema',
};

export const ALERT_ACTIONS = ['auth.failed', 'auth.blocked'];

export const changeSummary = (row: AuditRow): string => {
  const first = row.changes[0];
  if (!first) return row.entity_label ?? '';
  const text = first.from && first.to ? `${first.field}: ${first.from} → ${first.to}` : `${first.field}: ${first.to ?? first.from}`;
  return row.changes.length > 1 ? `${text} y ${row.changes.length - 1} más` : text;
};

export const hasCode = (row: AuditRow, term: string): boolean => {
  const match = term.trim().match(/^plt-?(\d+)$/i);
  return Boolean(match && row.repeated?.numbers.includes(Number(match[1])));
};

export const isDeletion = (row: AuditRow) => /\.(deleted|voided)$/.test(row.action);
