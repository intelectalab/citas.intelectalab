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
