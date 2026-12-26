import SaaSPlansTable from '@/features/plans/components/SaaSPlansTable';
import SaaSAddonsTable from '@/features/plans/components/SaaSAddonsTable';
import PlanModulesMatrix from '@/features/plans/components/PlanModulesMatrix';

export default function SaaSPlansPage() {
  return (
    <div className="space-y-8">
      <div className="min-h-[calc(100vh-7rem)]">
        <SaaSPlansTable />
      </div>
      <PlanModulesMatrix />
      <SaaSAddonsTable />
    </div>
  );
}
