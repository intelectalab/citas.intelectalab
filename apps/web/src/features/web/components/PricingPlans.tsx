import type { ComponentProps } from 'react';
import { CORE_MODULE_LABELS, MODULE_LABELS, OPTIONAL_MODULE_KEYS } from '@/lib/modules';
import PlanTable from './PlanTable';

export default function PricingPlans(props: Omit<ComponentProps<typeof PlanTable>, 'core' | 'optional'>) {
  return <PlanTable {...props} core={Object.values(CORE_MODULE_LABELS)} optional={OPTIONAL_MODULE_KEYS.map((key) => ({ key, name: MODULE_LABELS[key] }))} />;
}
