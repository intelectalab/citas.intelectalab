import type { ClientesSchemas } from '@/types/panel';

export type PickedCustomer = ClientesSchemas['PickedCustomer'];

export interface DraftCustomer {
  first_name: string;
  last_name: string;
  phone: string;
  dependent_name?: string;
  same_phone?: boolean;
}

const NUMERIC = /^[\d\s+()-]+$/;

export const isNumeric = (query: string) => NUMERIC.test(query.trim());

export const searchable = (query: string) => {
  const text = query.trim();
  return isNumeric(text) ? text.replace(/\D/g, '').length >= 3 : text.length >= 2;
};

export const plain = (text: string) => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

export interface Part { text: string; hit: boolean }

export const highlightParts = (text: string, query: string): Part[] => {
  const chars = [...text];
  const hits = new Array<boolean>(chars.length).fill(false);

  if (searchable(query)) {
    if (isNumeric(query)) {
      const places = chars.map((char, index) => ({ char, index })).filter(({ char }) => /\d/.test(char));
      const digits = query.replace(/\D/g, '');
      const at = places.map(({ char }) => char).join('').indexOf(digits);
      if (at >= 0) places.slice(at, at + digits.length).forEach(({ index }) => { hits[index] = true; });
    } else {
      const flat = chars.map((char) => plain(char).slice(0, 1) || ' ').join('');
      plain(query).split(/\s+/).filter(Boolean).forEach((word) => {
        const at = flat.indexOf(word);
        if (at >= 0) for (let i = at; i < at + word.length; i++) hits[i] = true;
      });
    }
  }

  return chars.reduce<Part[]>((parts, char, index) => {
    const last = parts[parts.length - 1];
    if (last && last.hit === hits[index]) last.text += char;
    else parts.push({ text: char, hit: hits[index] });
    return parts;
  }, []);
};

export const visitAgo = (local: string | null | undefined, today: Date = new Date()): string => {
  if (!local) return '';
  const [year, month, day] = local.slice(0, 10).split('-').map(Number);
  const days = Math.round((new Date(today.getFullYear(), today.getMonth(), today.getDate()).getTime() - new Date(year, month - 1, day).getTime()) / 86400000);
  if (days <= 0) return 'vino hoy';
  if (days === 1) return 'vino ayer';
  if (days < 14) return `vino hace ${days} días`;
  if (days < 60) return `vino hace ${Math.round(days / 7)} semanas`;
  const months = Math.round(days / 30.4);
  return months < 24 ? `vino hace ${months} meses` : `vino hace ${Math.floor(days / 365)} años`;
};

export const initialsOf = (first?: string | null, last?: string | null) =>
  `${(first ?? '').trim().charAt(0)}${(last ?? '').trim().charAt(0)}`.toUpperCase() || '?';

export const splitName = (query: string): { first_name: string; last_name: string } => {
  const words = query.trim().split(/\s+/).filter(Boolean).map((word) => (word === word.toLowerCase() ? word.charAt(0).toUpperCase() + word.slice(1) : word));
  if (words.length <= 1) return { first_name: words[0] ?? '', last_name: '' };
  if (words.length === 2) return { first_name: words[0], last_name: words[1] };
  return { first_name: words.slice(0, -2).join(' '), last_name: words.slice(-2).join(' ') };
};
