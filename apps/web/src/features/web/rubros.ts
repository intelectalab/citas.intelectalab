import type { CSSProperties } from 'react';
import type { WebBusinessType } from './web';

export const WALL_ORDER = ['salon', 'nails', 'aesthetics', 'tattoo', 'physio', 'barber', 'medical', 'psychology', 'podiatry', 'nutrition', 'dental', 'vet', 'fitness', 'kids_therapy', 'grooming', 'dog_training'];

export const MOSAIC_ORDER = ['barber', 'salon', 'nails', 'aesthetics', 'tattoo', 'physio', 'dental', 'medical', 'psychology', 'podiatry', 'nutrition', 'fitness', 'kids_therapy', 'vet', 'grooming', 'dog_training'];

export const DEFAULT_BIG = ['salon', 'barber', 'dental', 'vet'];

const GROUP_PHRASES: Record<string, string> = {
  'Belleza y cuidado personal': 'Reservas desde Instagram, comisiones que se calculan solas y paquetes.',
  'Salud y bienestar': 'Fichas privadas, controles que se avisan solos y atención en línea.',
  Mascotas: 'Una ficha por mascota y varias mascotas por tutor.',
};

export const groupPhrase = (group: { name: string; benefits?: string[] }) => GROUP_PHRASES[group.name] ?? (group.benefits ?? []).join('. ');

export function sortTypes<T extends { slug: string }>(types: T[], order: string[]): T[] {
  const place = (slug: string) => {
    const index = order.indexOf(slug);
    return index < 0 ? order.length : index;
  };
  return [...types].sort((a, b) => place(a.slug) - place(b.slug));
}

export function toneVars(type: Pick<WebBusinessType, 'tones'> | null | undefined): CSSProperties {
  const tones = type?.tones;
  return {
    '--d': tones?.dark ?? 'var(--brand-solid)',
    '--a': tones?.accent ?? 'var(--brand-cta)',
    '--s': tones?.soft ?? 'var(--brand-soft)',
    '--dt': tones?.on_dark ?? 'var(--brand-on)',
    '--at': tones?.on_accent ?? 'var(--brand-cta-on)',
  } as CSSProperties;
}

export function fillSpan(cells: number, columns: number): number {
  return columns - (cells % columns);
}

export function wallSpans(total: number, big: number) {
  const cells = big * 4 + (total - big);
  return { wide: fillSpan(cells, 6), medium: fillSpan(cells, 4), small: fillSpan(big * 2 + (total - big), 2) };
}

export function nearbyTypes<T extends { slug: string; group?: string | null }>(types: T[], current: { slug: string; group?: string | null }, count = 4): T[] {
  const others = sortTypes(types.filter((type) => type.slug !== current.slug), MOSAIC_ORDER);
  return [...others.filter((type) => type.group === current.group), ...others.filter((type) => type.group !== current.group)].slice(0, count);
}

export function duration(minutes: number): string {
  const hours = Math.floor(minutes / 60);
  const rest = minutes % 60;
  return [hours ? `${hours} h` : '', rest ? `${rest} min` : ''].filter(Boolean).join(' ') || '0 min';
}
