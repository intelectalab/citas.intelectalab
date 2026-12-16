import type { Option } from '@/app/components/common/Select';

export const RUBRO_GROUPS = ['Belleza y cuidado personal', 'Salud y bienestar', 'Mascotas'] as const;

export const OTHER_GROUP = 'Otro rubro';

interface RubroLike {
  id: string;
  name: string;
  slug?: string;
  group?: string | null;
  sort_order?: number;
}

const position = (type: RubroLike) => {
  if (type.slug === 'generic') return RUBRO_GROUPS.length + 1;
  const at = RUBRO_GROUPS.indexOf((type.group ?? '') as (typeof RUBRO_GROUPS)[number]);
  return at < 0 ? RUBRO_GROUPS.length : at;
};

export function sortRubros<T extends RubroLike>(types: T[]): T[] {
  return [...types].sort((a, b) => position(a) - position(b) || (a.sort_order ?? 0) - (b.sort_order ?? 0) || a.name.localeCompare(b.name));
}

export function rubroOptions<T extends RubroLike>(types: T[], label: (type: T) => string = (type) => type.name): Option[] {
  return sortRubros(types).map((type) => ({ value: type.id, label: label(type), group: position(type) < RUBRO_GROUPS.length ? type.group ?? OTHER_GROUP : OTHER_GROUP }));
}
