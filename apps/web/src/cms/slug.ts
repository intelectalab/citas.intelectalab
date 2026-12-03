import type { Field } from 'payload';

export function toSlug(text: string): string {
  return text
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 80);
}

export function slugField(from: string): Field {
  return {
    name: 'slug',
    label: 'Dirección',
    type: 'text',
    unique: true,
    index: true,
    admin: { position: 'sidebar', description: 'Se arma sola con el título, sin tildes. Puedes cambiarla.' },
    hooks: {
      beforeValidate: [
        ({ value, data }) => {
          const base = typeof value === 'string' && value.trim() ? value : String((data as Record<string, unknown> | undefined)?.[from] ?? '');
          return toSlug(base);
        },
      ],
    },
    validate: (value: unknown) => (typeof value === 'string' && /^[a-z0-9-]+$/.test(value) ? true : 'Escribe el título primero para armar la dirección.'),
  };
}
