import type { ServiciosSchemas } from '@/types/panel';
export const CATEGORY_COLORS = ['#3C7DC4', '#0F9D8A', '#7C5CC4', '#D9467A', '#E0812E', '#C9A227', '#4C9A2A', '#64748B'];

export type ServiceCategoryRow = ServiciosSchemas['ServiceCategoryRow'];

export const categoryColor = (color?: string | null) => color || '#94A3B8';

export type TaxMode = 'company' | 'exonerated' | 'unaffected' | 'custom';

export interface TaxChoice {
  mode: TaxMode;
  rate: string;
}

export const companyTaxRate = (rules?: Record<string, unknown> | null) => Number(rules?.['pos.tax_rate'] ?? 18);

export const taxChoiceOf = (row?: { tax_mode?: string | null; tax_rate?: number | string | null } | null): TaxChoice => {
  const mode = (['exonerated', 'unaffected', 'custom'] as const).find((value) => value === row?.tax_mode) ?? 'company';
  return { mode, rate: mode === 'custom' && row?.tax_rate !== null && row?.tax_rate !== undefined ? String(Number(row.tax_rate)) : '' };
};

export const taxPayload = (choice: TaxChoice) => ({
  tax_mode: choice.mode,
  tax_rate: choice.mode === 'custom' ? Number(choice.rate || 0) : null,
});

export const taxLabel = (rules: Record<string, unknown> | null | undefined, row?: { tax_mode?: string | null; tax_rate?: number | string | null } | null) => {
  const choice = taxChoiceOf(row);
  if (choice.mode === 'exonerated') return 'Exonerado de IGV';
  if (choice.mode === 'unaffected') return 'Inafecto al IGV';
  const rate = choice.mode === 'custom' ? Number(choice.rate || 0) : companyTaxRate(rules);
  return choice.mode === 'company' ? `Como la empresa: IGV ${rate} %` : `IGV ${rate} %`;
};

export const taxBadge = (row?: { tax_mode?: string | null; tax_rate?: number | string | null } | null): string | null => {
  const choice = taxChoiceOf(row);
  if (choice.mode === 'exonerated') return 'Exonerado';
  if (choice.mode === 'unaffected') return 'Inafecto';
  if (choice.mode === 'custom') return `IGV ${Number(choice.rate || 0)} %`;
  return null;
};

export const taxNote = (rules?: Record<string, unknown> | null, row?: { tax_mode?: string | null; tax_rate?: number | string | null } | null) => {
  const choice = taxChoiceOf(row);
  if (choice.mode === 'exonerated') return 'exonerado de IGV';
  if (choice.mode === 'unaffected') return 'inafecto al IGV';
  const included = rules?.['pos.prices_include_tax'] !== false;
  const rate = choice.mode === 'custom' ? Number(choice.rate || 0) : companyTaxRate(rules);
  return included ? `IGV ${rate} % incluido` : `sin IGV: al cobrar se suma el ${rate} %`;
};
