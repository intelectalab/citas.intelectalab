export const AGENDA_COPY_KEY = 'agenda_sin_internet';
export const DEFAULT_IDLE_MINUTES = 30;
export const WHOLE_DAY = 1440;

const HIDDEN = new Set(['cancelled', 'no_show']);

export type AgendaRow = { time: string; client: string; service: string; pro: string; branch: string | null; status: string };
export type AgendaCopy = { owner: string; business: string; day: string; saved_at: number; idle_minutes: number; items: AgendaRow[] };

type Named = { name?: string | null } | null | undefined;
type Pro = { display_name?: string | null } | null | undefined;
type Source = { starts_at: string | null; status: string; status_name: string; customer?: Named; dependent?: Named; service?: Named; professional?: Pro; branch?: Named };

export const localDay = (at = new Date()) => `${at.getFullYear()}-${String(at.getMonth() + 1).padStart(2, '0')}-${String(at.getDate()).padStart(2, '0')}`;

export const agendaPrefKey = (user: string) => `${AGENDA_COPY_KEY}:${user}`;

export function clearAgendaCopy(): void {
  try {
    localStorage.removeItem(AGENDA_COPY_KEY);
  } catch {}
}

export function readAgendaCopy(): AgendaCopy | null {
  try {
    return JSON.parse(localStorage.getItem(AGENDA_COPY_KEY) ?? 'null');
  } catch {
    return null;
  }
}

export function dropStaleCopy(owner: string | null, day = localDay()): void {
  const copy = readAgendaCopy();
  if (!copy || copy.owner !== owner || copy.day !== day) clearAgendaCopy();
}

export function agendaRows(list: Source[], day: string): AgendaRow[] {
  const shown = list.filter((row) => !HIDDEN.has(row.status) && row.starts_at?.startsWith(day));
  const branches = new Set(shown.map((row) => row.branch?.name).filter(Boolean));
  return shown.map((row) => ({
    time: row.starts_at!.slice(11, 16),
    client: [row.customer?.name, row.dependent?.name].filter(Boolean).join(' · ') || 'Sin nombre',
    service: row.service?.name ?? '',
    pro: row.professional?.display_name ?? '',
    branch: branches.size > 1 ? row.branch?.name ?? null : null,
    status: row.status_name,
  })).sort((a, b) => a.time.localeCompare(b.time));
}

export function saveAgendaCopy(copy: AgendaCopy): void {
  try {
    localStorage.setItem(AGENDA_COPY_KEY, JSON.stringify(copy));
  } catch {
    clearAgendaCopy();
  }
}

export function readPref(user: string): boolean | null {
  try {
    const value = localStorage.getItem(agendaPrefKey(user));
    return value === null ? null : value === '1';
  } catch {
    return null;
  }
}

export function savePref(user: string, on: boolean): void {
  try {
    localStorage.setItem(agendaPrefKey(user), on ? '1' : '0');
  } catch {}
  if (!on) clearAgendaCopy();
}
