const pad = (n: number) => String(n).padStart(2, '0');

export const TYPED_DATE_KEYS = /^[0-9/.-]$/;
export const TYPED_TIME_KEYS = /^[0-9:.hH]$/;

export function parseTypedDate(text: string, today = new Date()): string | null {
  const clean = text.trim();
  if (!clean) return null;
  let parts: string[];
  if (/^\d{8}$/.test(clean)) parts = [clean.slice(0, 2), clean.slice(2, 4), clean.slice(4)];
  else if (/^\d{6}$/.test(clean)) parts = [clean.slice(0, 2), clean.slice(2, 4), clean.slice(4)];
  else if (/^\d{4}$/.test(clean)) parts = [clean.slice(0, 2), clean.slice(2)];
  else parts = clean.split(/[/.-]/);
  if (parts.length < 2 || parts.length > 3 || parts.some((part) => !/^\d{1,4}$/.test(part))) return null;
  const day = Number(parts[0]);
  const month = Number(parts[1]);
  let year = parts[2] === undefined ? today.getFullYear() : Number(parts[2]);
  if (parts[2] !== undefined && parts[2].length <= 2) year += 2000;
  if (parts[2] !== undefined && parts[2].length === 3) return null;
  const date = new Date(year, month - 1, day);
  if (date.getFullYear() !== year || date.getMonth() !== month - 1 || date.getDate() !== day) return null;
  return `${year}-${pad(month)}-${pad(day)}`;
}

export function parseTypedTime(text: string): string | null {
  const clean = text.trim().toLowerCase().replace(/\s+/g, '');
  if (!clean) return null;
  let hours: number;
  let minutes: number;
  const split = clean.match(/^(\d{1,2})[:.h](\d{0,2})$/);
  if (split) {
    hours = Number(split[1]);
    minutes = split[2] === '' ? 0 : Number(split[2]);
  } else if (/^\d{1,4}$/.test(clean)) {
    if (clean.length <= 2) {
      hours = Number(clean);
      minutes = 0;
    } else {
      hours = Number(clean.slice(0, clean.length - 2));
      minutes = Number(clean.slice(-2));
    }
  } else {
    return null;
  }
  if (hours > 23 || minutes > 59) return null;
  return `${pad(hours)}:${pad(minutes)}`;
}

export const shiftISO = (iso: string, days: number, months = 0): string => {
  const [year, month, day] = iso.split('-').map(Number);
  if (months) {
    const last = new Date(year, month - 1 + months + 1, 0).getDate();
    const date = new Date(year, month - 1 + months, Math.min(day, last));
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
  }
  const date = new Date(year, month - 1, day + days);
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
};
