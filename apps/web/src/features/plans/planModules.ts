import type { PlanesSchemas } from '@/types/panel';

export type PlanModules = PlanesSchemas['PlanModules'];

export type PlanModuleImpact = PlanesSchemas['PlanModuleImpact'];

export const moduleImpact = (error: unknown): PlanModuleImpact | null => {
  const response = (error as { response?: { status?: number; data?: PlanModuleImpact } })?.response;
  return response?.status === 409 && response.data?.code === 'PLAN_MODULE_AFFECTS' ? response.data : null;
};
