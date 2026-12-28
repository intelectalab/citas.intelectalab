import type { ReportesSchemas } from '@/types/panel';
import { formatMoney } from '@/lib/currency';
import { formatDate } from '@/features/appointments/appointments';
import { delta } from './reports';

export type BuilderOptions = ReportesSchemas['ReportBuilderOptions'];
export type BuilderMetric = BuilderOptions['metrics'][number];
export type MetricKey = ReportesSchemas['ReportMetric'];
export type GroupKey = ReportesSchemas['ReportGroup'];
export type FilterKey = keyof ReportesSchemas['ReportFilters'];
export type BuilderResult = ReportesSchemas['ReportResult'];
export type BuilderRow = BuilderResult['rows'][number];
export type SavedReport = ReportesSchemas['SavedReport'];
export type ReportSchedule = ReportesSchemas['ReportSchedule'];
export type ReportRows = ReportesSchemas['ReportRows'];
export type ReportDetailRow = ReportesSchemas['ReportDetailRow'];

export interface BuilderQuery {
  group: GroupKey;
  metrics: MetricKey[];
  metric: MetricKey;
  period: string;
  from: string | null;
  to: string | null;
  compare: boolean;
  filters: Partial<Record<FilterKey, string>>;
  sort: string | null;
  desc: boolean;
  page: number;
}

const FILTER_PARAMS: Record<FilterKey, string> = {
  branch_id: 'sede',
  professional_id: 'profesional',
  service_id: 'servicio',
  category_id: 'categoria',
  channel: 'canal',
  payment: 'pago',
  status: 'estado',
};

export const FILTER_KEYS = Object.keys(FILTER_PARAMS) as FilterKey[];

export const presetQuery = (preset: BuilderOptions['presets'][number], options: BuilderOptions): BuilderQuery => ({
  group: preset.group,
  metrics: preset.metrics,
  metric: preset.metrics[0],
  period: preset.period,
  from: null,
  to: null,
  compare: options.unlocked,
  filters: {},
  sort: null,
  desc: false,
  page: 1,
});

export const firstQuery = (options: BuilderOptions): BuilderQuery | null => {
  const preset = options.presets.find((item) => !item.locked);
  return preset ? presetQuery(preset, options) : null;
};

export const savedQuery = (definition: SavedReport['definition']): BuilderQuery => ({
  group: definition.group,
  metrics: definition.metrics,
  metric: definition.metric ?? definition.metrics[0],
  period: definition.period,
  from: definition.from ?? null,
  to: definition.to ?? null,
  compare: definition.compare ?? false,
  filters: definition.filters ?? {},
  sort: definition.sort ?? null,
  desc: definition.desc ?? false,
  page: 1,
});

export const toParams = (query: BuilderQuery): string => {
  const params = new URLSearchParams({ por: query.group, columnas: query.metrics.join(','), cifra: query.metric, periodo: query.period });
  if (query.period === 'custom') {
    if (query.from) params.set('desde', query.from);
    if (query.to) params.set('hasta', query.to);
  }
  if (query.compare) params.set('comparar', '1');
  FILTER_KEYS.forEach((key) => {
    const value = query.filters[key];
    if (value) params.set(FILTER_PARAMS[key], value);
  });
  if (query.sort) params.set('orden', `${query.desc ? '-' : ''}${query.sort}`);
  if (query.page > 1) params.set('pagina', String(query.page));
  return params.toString();
};

const ISO_DATE = /^\d{4}-\d{2}-\d{2}$/;

export const fromParams = (search: string, options: BuilderOptions): BuilderQuery | null => {
  const params = new URLSearchParams(search);
  const group = options.groups.find((item) => item.value === params.get('por'))?.value;
  const known = (key: string | null | undefined): key is MetricKey => options.metrics.some((item) => item.key === key);
  const metrics = [...new Set((params.get('columnas') ?? '').split(','))].filter(known);
  if (!group || metrics.length === 0) return null;

  const metric = params.get('cifra');
  const period = params.get('periodo');
  const order = params.get('orden');
  const sort = order?.replace(/^-/, '') ?? null;
  const date = (key: string) => (ISO_DATE.test(params.get(key) ?? '') ? params.get(key) : null);
  const page = Number(params.get('pagina') ?? 1);
  const filters: BuilderQuery['filters'] = {};
  FILTER_KEYS.forEach((key) => {
    const value = params.get(FILTER_PARAMS[key]);
    if (value) filters[key] = value;
  });

  return {
    group,
    metrics,
    metric: known(metric) && metrics.includes(metric) ? metric : metrics[0],
    period: options.periods.some((item) => item.value === period) ? String(period) : '30',
    from: date('desde'),
    to: date('hasta'),
    compare: params.get('comparar') === '1',
    filters,
    sort: sort === 'label' || (known(sort) && metrics.includes(sort)) ? sort : null,
    desc: order?.startsWith('-') ?? false,
    page: Number.isInteger(page) && page > 0 ? page : 1,
  };
};

export const toBody = (query: BuilderQuery) => ({
  ...query,
  from: query.period === 'custom' ? query.from : null,
  to: query.period === 'custom' ? query.to : null,
});

export const isReady = (query: BuilderQuery) => query.period !== 'custom' || Boolean(query.from && query.to);

const sameList = (a: string[], b: string[]) => a.length === b.length && a.every((item) => b.includes(item));

export const isPreset = (preset: BuilderOptions['presets'][number], query: BuilderQuery) =>
  preset.group === query.group && sameList(preset.metrics, query.metrics) && !FILTER_KEYS.some((key) => key !== 'branch_id' && query.filters[key]);

export const isSameReport = (a: BuilderQuery, b: BuilderQuery) => {
  const clean = (query: BuilderQuery) => toParams({ ...query, page: 1, metrics: [...query.metrics].sort() });
  return clean(a) === clean(b);
};

export const formatMetric = (metric: Pick<BuilderMetric, 'type'> | undefined, value: string | null | undefined, currency?: string, short = false): string => {
  if (value === null || value === undefined) return 'Sin datos';
  if (metric?.type === 'money') return formatMoney(value, currency, short ? 0 : undefined);
  if (metric?.type === 'percent') return `${value} %`;
  return Number(value).toLocaleString('es-PE');
};

export interface Change {
  text: string;
  tone: 'good' | 'bad' | 'same';
}

export const changeOf = (metric: Pick<BuilderMetric, 'type' | 'better'>, current: string | null | undefined, previous: string | null | undefined): Change | null => {
  if (current === null || current === undefined || previous === null || previous === undefined) return { text: 'Sin datos para comparar', tone: 'same' };
  const now = Number(current);
  const before = Number(previous);
  if (now === before) return { text: 'Igual que el periodo anterior', tone: 'same' };
  const up = now > before;
  const tone = up === (metric.better === 'up') ? 'good' : 'bad';
  if (metric.type === 'percent') {
    const points = Math.abs(now - before);
    return { text: `${points} ${points === 1 ? 'punto' : 'puntos'} ${up ? 'más' : 'menos'} que el periodo anterior`, tone };
  }
  const percent = delta(now, before);
  if (percent === null) return { text: 'En el periodo anterior no hubo', tone };
  if (percent === 0) return { text: `Casi igual que el periodo anterior`, tone: 'same' };
  return { text: `${Math.abs(percent).toLocaleString('es-PE')} % ${up ? 'más' : 'menos'} que el periodo anterior`, tone };
};

const WEEKDAY_SHORT = ['', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];

export const axisLabel = (group: GroupKey, key: string): string => {
  if (group === 'day' || group === 'week') return formatDate(key, { day: 'numeric', month: 'short' });
  if (group === 'month') return formatDate(`${key}-01`, { month: 'short' });
  if (group === 'weekday') return WEEKDAY_SHORT[Number(key)] ?? key;
  if (group === 'hour') return `${Number(key)}h`;
  return key;
};

export const highest = (points: BuilderResult['chart']) =>
  points.reduce<BuilderResult['chart'][number] | null>((top, point) => (Number(point.value ?? 0) > Number(top?.value ?? 0) ? point : top), null);

const BAR_WORDS: Partial<Record<GroupKey, string>> = { day: 'un día', week: 'una semana', month: 'un mes', hour: 'una hora del día', weekday: 'un día de la semana' };

export const chartHelp = (group: GroupKey, metric: string) => `Cada barra es ${BAR_WORDS[group] ?? 'una fila'}: más alta, más ${metric.toLowerCase()}. Toca una para ver su cifra.`;

export const parseEmails = (text: string): string[] => [...new Set(text.split(/[\s,;]+/).map((item) => item.trim().toLowerCase()).filter(Boolean))];

export const FREQUENCIES = [
  { value: 'daily', label: 'Cada día' },
  { value: 'weekly', label: 'Cada lunes' },
  { value: 'monthly', label: 'El primero de cada mes' },
];
