import type { ComisionesSchemas } from '@/types/panel';
export type CommissionStatus = ComisionesSchemas['CommissionStatus'];

export type CommissionEntry = ComisionesSchemas['CommissionEntry'];

export type CommissionByProfessional = ComisionesSchemas['CommissionByProfessional'];

export type CommissionSettings = ComisionesSchemas['CommissionSettings'];

export type CommissionsPayload = ComisionesSchemas['CommissionsData'];

export type RuleType = ComisionesSchemas['CommissionRuleType'];

export type CommissionRule = ComisionesSchemas['CommissionRule'];

export type RulesPayload = ComisionesSchemas['CommissionRulesData'];

export type RulePreview = ComisionesSchemas['CommissionRulePreview'];

export const STATUS_TONES: Record<CommissionStatus, string> = {
  calculated: 'bg-sky-50 text-sky-700',
  approved: 'bg-amber-50 text-amber-700',
  paid: 'bg-emerald-50 text-emerald-700',
};

export const percentText = (value: number) => `${Number(value).toLocaleString('es-PE', { maximumFractionDigits: 2 })} %`;
