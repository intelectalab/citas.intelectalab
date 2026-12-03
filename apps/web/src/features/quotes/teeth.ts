import { TEETH_ROWS } from '@/features/records/records';

const ORDER = TEETH_ROWS.flat();
const ALL = new Set(ORDER);

export const teethInZone = (zone: string | null | undefined): string[] => {
  const found = (zone ?? '').match(/(?<!\d)\d{2}(?!\d)/g)?.filter((tooth) => ALL.has(tooth)) ?? [];
  return ORDER.filter((tooth) => found.includes(tooth));
};

export const zoneFromTeeth = (teeth: string[]): string => {
  const sorted = ORDER.filter((tooth) => teeth.includes(tooth));
  if (!sorted.length) return '';
  return sorted.length === 1 ? `Pieza ${sorted[0]}` : `Piezas ${sorted.join(', ')}`;
};

export interface TeethLine<T> {
  item: T;
  teeth: string[];
}

export const teethByLine = <T extends { zone: string | null; teeth?: string[] }>(items: T[]): TeethLine<T>[] =>
  items
    .map((item) => ({ item, teeth: item.teeth ?? teethInZone(item.zone) }))
    .filter((line) => line.teeth.length > 0);

export const markedTeeth = <T extends { description: string }>(lines: TeethLine<T>[]): Map<string, string[]> => {
  const marked = new Map<string, string[]>();
  lines.forEach(({ item, teeth }) =>
    teeth.forEach((tooth) => {
      const names = marked.get(tooth) ?? [];
      if (!names.includes(item.description)) marked.set(tooth, [...names, item.description]);
    }),
  );
  return marked;
};
