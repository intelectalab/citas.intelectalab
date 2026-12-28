import type { ConsolaReportesSchemas } from '@/types/panel';

export type Options = ConsolaReportesSchemas['ConsoleReportOptions'];
export type Result = ConsolaReportesSchemas['ConsoleReportResult'];
export type ResultRow = Result['rows'][number];
export type Group = ConsolaReportesSchemas['ConsoleReportGroup'];
export type Metric = ConsolaReportesSchemas['ConsoleReportMetric'];
export type Payments = ConsolaReportesSchemas['ConsoleReportPayments'];
export type Saved = ConsolaReportesSchemas['ConsoleSavedReport'];
export type SavedList = ConsolaReportesSchemas['ConsoleSavedReports'];
export type FilterKey = keyof ConsolaReportesSchemas['ConsoleReportFilters'];

export interface Query {
  group: Group;
  metrics: Metric[];
  metric: Metric;
  period: string;
  from: string | null;
  to: string | null;
  compare: boolean;
  filters: Partial<Record<FilterKey, string>>;
  sort: string | null;
  desc: boolean;
  page: number;
}

export const FILTERS: { key: FilterKey; name: string; all: string }[] = [
  { key: 'plan', name: 'Plan', all: 'Plan: todos' },
  { key: 'business_type', name: 'Rubro', all: 'Rubro: todos' },
  { key: 'channel', name: 'Canal', all: 'Canal: todos' },
  { key: 'payment', name: 'Medio de pago', all: 'Pago: todos' },
];

export const presetQuery = (preset: Options['presets'][number]): Query => ({
  group: preset.group, metrics: preset.metrics, metric: preset.metrics[0], period: preset.period, from: null, to: null, compare: true, filters: {}, sort: null, desc: true, page: 1,
});

export const savedQuery = (definition: Saved['definition']): Query => ({
  group: definition.group,
  metrics: definition.metrics,
  metric: definition.metric ?? definition.metrics[0],
  period: definition.period,
  from: definition.from ?? null,
  to: definition.to ?? null,
  compare: definition.compare ?? true,
  filters: { ...definition.filters },
  sort: definition.sort ?? null,
  desc: definition.desc ?? true,
  page: 1,
});

export const isReady = (query: Query) => query.period !== 'custom' || Boolean(query.from && query.to);

export const toBody = (query: Query) => ({ ...query, from: query.period === 'custom' ? query.from : null, to: query.period === 'custom' ? query.to : null });

export const sameQuery = (a: Query, b: Query) => {
  const plain = (query: Query) => {
    const { page: _page, filters, metrics, ...rest } = toBody(query);
    return JSON.stringify([Object.entries(rest).sort(), Object.entries(filters).filter(([, value]) => value).sort(), [...metrics].sort()]);
  };
  return plain(a) === plain(b);
};
