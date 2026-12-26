'use client';

import { AppModal } from '@/app/components/ui/modals/AppModal';
import type { PlanModuleImpact } from '../planModules';

export default function ModuleImpactModal({ impact, busy = false, onConfirm, onClose }: { impact: PlanModuleImpact | null; busy?: boolean; onConfirm: () => void; onClose: () => void }) {
  const rest = impact ? impact.affected - impact.names.length : 0;

  return (
    <AppModal
      isOpen={impact !== null}
      variant="danger"
      title={impact ? `${impact.affected} ${impact.affected === 1 ? 'negocio lo pierde' : 'negocios lo pierden'}` : ''}
      message={impact ? (
        <span className="block space-y-2" data-module-impact={impact.affected}>
          <span className="block">{impact.message}</span>
          {impact.names.length > 0 && <span className="block font-semibold">{impact.names.join(', ')}{rest > 0 ? ` y ${rest} más` : ''}</span>}
        </span>
      ) : ''}
      confirmText="Sí, quitar"
      isLoading={busy}
      onConfirm={onConfirm}
      onClose={onClose}
    />
  );
}
