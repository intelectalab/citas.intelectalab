import type { PortalSchemas } from '@/types/panel';
export type PortalAppointment = PortalSchemas['PortalAppointment'];

export type PortalPolicies = PortalSchemas['PortalPolicies'];

export type PortalDependent = PortalSchemas['PortalDependent'];

export type PortalOverview = PortalSchemas['PortalOverview'];

export type PortalService = PortalSchemas['PortalService'];

export type PortalCatalog = PortalSchemas['PortalCatalog'];

export type PortalWaitlistEntry = PortalSchemas['PortalWaitlistEntry'];

export type PortalDay = PortalSchemas['PortalDay'];

export type PortalAvailability = PortalSchemas['PortalAvailability'];

export const portalError = (error: any, fallback: string): string => {
  const errors = error?.response?.data?.errors;
  if (errors) {
    const first = Object.values(errors)[0];
    if (Array.isArray(first) && first[0]) return String(first[0]);
  }
  return error?.response?.data?.message || fallback;
};

const WAIT_DAYS = ['domingos', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábados'];

const joinWords = (parts: string[]) => parts.length > 1 ? `${parts.slice(0, -1).join(', ')} y ${parts[parts.length - 1]}` : parts.join('');

export const waitlistTimeLabel = (entry: Pick<PortalWaitlistEntry, 'windows' | 'time_from' | 'time_to'>) => {
  const windows = entry.windows ?? [];

  if (windows.length > 0) {
    const hours = (w: (typeof windows)[number]) => w.to && !w.from ? 'por la mañana' : w.from && !w.to ? 'por la tarde' : w.from && w.to ? `de ${w.from} a ${w.to}` : '';
    const anyHour = windows.every((w) => hours(w) === '');

    return anyHour
      ? `los ${joinWords(windows.map((w) => WAIT_DAYS[w.day]))}`
      : joinWords(windows.map((w) => `los ${WAIT_DAYS[w.day]} ${hours(w) || 'a cualquier hora'}`));
  }

  return entry.time_from && entry.time_to ? `entre las ${entry.time_from} y las ${entry.time_to}`
    : entry.time_to ? `hasta las ${entry.time_to}`
    : entry.time_from ? `desde las ${entry.time_from}`
    : 'a cualquier hora';
};
