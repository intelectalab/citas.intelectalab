'use client';

import { Fragment, useState } from 'react';
import { ListChecks } from 'lucide-react';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import SectionTitle from '@/app/components/common/SectionTitle';
import Switch from '@/app/components/common/Switch';
import { useLoad } from '@/hooks/useLoad';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { money } from '@/features/sales/sales';
import { moduleImpact, type PlanModuleImpact, type PlanModules } from '../planModules';
import ModuleImpactModal from './ModuleImpactModal';

interface Change {
  plan_id: string;
  module: string;
  enabled: boolean;
}

export default function PlanModulesMatrix() {
  const { data, setData, error, setError } = useLoad<PlanModules>(() => api.get<PlanModules>('/admin/plan-modules').then((res) => res.data), [], (err) => apiError(err, 'No se pudo cargar qué incluye cada plan.'));
  const [busy, setBusy] = useState('');
  const [notice, setNotice] = useState('');
  const [asking, setAsking] = useState<{ change: Change; impact: PlanModuleImpact } | null>(null);

  if (!data) return error ? <ErrorAlert message={error} /> : null;

  const apply = async (change: Change, confirm = false) => {
    try {
      setBusy(`${change.plan_id}:${change.module}`);
      setNotice('');
      setError('');
      const res = await api.put<PlanModules>('/admin/plan-modules', { ...change, ...(confirm ? { confirm: true } : {}) });
      setData(res.data);
      setAsking(null);
      const plan = data.plans.find((item) => item.id === change.plan_id)?.name;
      const name = data.modules.find((item) => item.key === change.module)?.name;
      setNotice(change.enabled ? `Listo: el plan ${plan} ahora incluye ${name}.` : `Listo: el plan ${plan} ya no incluye ${name}.`);
    } catch (err) {
      const impact = moduleImpact(err);
      if (impact) setAsking({ change, impact });
      else { setAsking(null); setError(apiError(err, 'No se pudo guardar el cambio.')); }
    } finally {
      setBusy('');
    }
  };

  const groups = [...new Map(data.modules.map((item) => [item.group_key ?? '', item.group_title ?? 'Otros'])).entries()];

  return (
    <section className="bg-white rounded-2xl border border-slate-200/80 shadow-xs" data-plan-modules>
      <div className="p-5 space-y-2">
        <SectionTitle><ListChecks size={16} className="text-brand-accent" /> Qué incluye cada plan</SectionTitle>
        <p className="text-xs text-slate-500">Cada cambio se guarda al momento. Si quitas algo que ya usan, primero te decimos cuántos negocios lo pierden. Quien lo pagó como complemento lo conserva.</p>
        <SuccessAlert message={notice} />
        <ErrorAlert message={error} />
      </div>
      <div className="overflow-x-auto border-t border-slate-100">
        <table className="w-full text-sm">
          <thead>
            <tr className="border-b border-slate-200">
              <th scope="col" className="sticky left-0 z-10 bg-white text-left px-5 py-3 text-xs font-semibold text-slate-600 min-w-[11rem]">Herramienta</th>
              {data.plans.map((plan) => (
                <th key={plan.id} scope="col" className="px-4 py-3 text-center min-w-[7.5rem]">
                  <span className="block text-sm font-bold text-brand-ink">{plan.name}</span>
                  <span className="block text-xs font-medium text-slate-500">{money(plan.price_monthly, plan.currency)} · {plan.tenants} {plan.tenants === 1 ? 'negocio' : 'negocios'}</span>
                  {plan.status !== 'active' && <span className="block text-xs font-medium text-slate-500">No se ofrece</span>}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {groups.map(([key, title]) => (
              <Fragment key={key}>
                <tr className="bg-slate-50">
                  <th scope="colgroup" colSpan={data.plans.length + 1} className="px-5 py-2 text-left text-xs font-bold text-slate-600"><span className="sticky left-5">{title}</span></th>
                </tr>
                {data.modules.filter((item) => (item.group_key ?? '') === key).map((item) => (
                  <tr key={item.key} className="border-b border-slate-100 last:border-0" data-module-row={item.key}>
                    <th scope="row" className="sticky left-0 z-10 bg-white text-left px-5 py-3 font-semibold text-slate-800" title={item.hint ?? undefined}>
                      {item.name}
                      {item.addons.length > 0 && <span className="block text-xs font-medium text-slate-500">También en: {item.addons.join(', ')}</span>}
                    </th>
                    {data.plans.map((plan) => (
                      <td key={plan.id} className="px-4 py-3 text-center" data-module-cell={`${plan.id}:${item.key}`}>
                        <Switch checked={plan.modules.includes(item.key)} disabled={busy !== ''} label={`${item.name} en el plan ${plan.name}`} onChange={(enabled) => apply({ plan_id: plan.id, module: item.key, enabled })} />
                      </td>
                    ))}
                  </tr>
                ))}
              </Fragment>
            ))}
          </tbody>
        </table>
      </div>
      <ModuleImpactModal impact={asking?.impact ?? null} busy={busy !== ''} onConfirm={() => asking && apply(asking.change, true)} onClose={() => setAsking(null)} />
    </section>
  );
}
