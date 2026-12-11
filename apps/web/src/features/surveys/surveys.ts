import type { EncuestasSchemas } from '@/types/panel';
export type SurveyConfig = EncuestasSchemas['SurveyConfig'];

export type Survey = EncuestasSchemas['Survey'];

export type ScoreStats = EncuestasSchemas['ScoreStats'];

export type SurveySummary = EncuestasSchemas['SurveySummary'];

export type Breakdown = EncuestasSchemas['Breakdown'];

export const scoreTone = (score: number | null) =>
  score === null ? 'bg-slate-100 text-slate-600' : score >= 9 ? 'bg-emerald-50 text-emerald-700' : score >= 7 ? 'bg-amber-50 text-amber-800' : 'bg-rose-50 text-rose-700';

export const FOLLOW_TONE: Record<string, string> = {
  pending: 'bg-rose-50 text-rose-700',
  contacted: 'bg-amber-50 text-amber-800',
  resolved: 'bg-emerald-50 text-emerald-700',
};

export const npsText = (value: number | null) => (value === null ? '—' : `${value > 0 ? '+' : ''}${value}`);

export const shortDate = (value: string | null) => {
  if (!value) return '—';
  const [day, time] = value.split('T');
  const [y, m, d] = day.split('-');
  return `${d}/${m}/${y}${time ? ` ${time}` : ''}`;
};
