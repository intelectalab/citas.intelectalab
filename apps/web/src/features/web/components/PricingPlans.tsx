'use client';

import { useState } from 'react';
import { createPortal } from 'react-dom';
import dynamic from 'next/dynamic';
import type { PublicPlan } from '@/features/subscriptions/components/PlanCard';
import SitePlanCard from './SitePlanCard';
import { freeMonthsLabel, yearlyFreeMonths, type WebPlan } from '../web';

const RegisterModal = dynamic(() => import('@/features/subscriptions/components/RegisterModal').then((mod) => mod.RegisterModal), { ssr: false });

export default function PricingPlans({ plans: list, allowSignup, showToggle = true, recommended, recommendedLabel }: { plans: WebPlan[]; allowSignup: boolean; showToggle?: boolean; recommended?: string | null; recommendedLabel?: string }) {
  const hit = recommended ? list.some((plan) => plan.slug === recommended) : false;
  const plans = hit ? list.map((plan) => ({ ...plan, is_popular: plan.slug === recommended })) : list;
  const [cycle, setCycle] = useState<'monthly' | 'yearly'>('monthly');
  const [selected, setSelected] = useState<PublicPlan | null>(null);
  const [opened, setOpened] = useState(false);
  const bestSaving = plans.reduce((best, plan) => {
    const full = plan.price_monthly * 12;
    return full > 0 && plan.price_yearly > 0 ? Math.max(best, Math.round(((full - plan.price_yearly) / full) * 100)) : best;
  }, 0);
  const freeMonths = yearlyFreeMonths(plans);
  const yearlyOffer = freeMonths > 0 ? freeMonthsLabel(freeMonths) : bestSaving > 0 ? `ahorra hasta ${bestSaving} %` : '';
  const anyYearly = plans.some((plan) => plan.price_yearly > 0);
  const ordered = [...plans].sort((a, b) => a.price_monthly - b.price_monthly);

  const pick = (plan: PublicPlan) => {
    if (!allowSignup) {
      window.location.href = '/register';
      return;
    }
    setOpened(true);
    setSelected(plan);
  };

  return (
    <div className="space-y-8" data-pricing>
      {showToggle && anyYearly && (
        <div className="flex justify-center">
          <div role="group" aria-label="Forma de pago" className="inline-flex p-1 rounded-xl bg-slate-100 border border-slate-200" data-cycle-toggle>
            {(['monthly', 'yearly'] as const).map((value) => (
              <button
                key={value}
                type="button"
                aria-pressed={cycle === value}
                data-cycle={value}
                onClick={() => setCycle(value)}
                className={`px-4 py-2 text-sm font-bold rounded-lg transition-colors cursor-pointer ${cycle === value ? 'bg-white text-brand-ink shadow-sm' : 'text-slate-500 hover:text-brand-ink'}`}
              >
                {value === 'monthly' ? 'Mensual' : 'Anual'}
                {value === 'yearly' && yearlyOffer && <span className="ml-1.5 text-[11px] font-bold text-emerald-700 bg-emerald-50 rounded-full px-1.5 py-0.5">{yearlyOffer}</span>}
              </button>
            ))}
          </div>
        </div>
      )}

      <div className={`grid grid-cols-1 md:grid-cols-2 ${plans.length >= 4 ? 'lg:grid-cols-4' : 'lg:grid-cols-3'} gap-5 items-stretch pt-4`}>
        {plans.map((plan, index) => (
          <SitePlanCard key={plan.id} plan={plan} previous={ordered[ordered.indexOf(plan) - 1] ?? null} cycle={cycle} onSelect={pick} index={index} badge={hit && plan.is_popular ? (recommendedLabel ?? 'Recomendado para ti') : undefined} />
        ))}
      </div>

      {cycle === 'yearly' && (
        <p className="text-center text-xs text-slate-500" data-yearly-note>{freeMonths > 0 && <strong className="font-bold text-brand-ink">Paga {12 - freeMonths} meses y usa 12. </strong>}El pago anual se hace por adelantado y también puede ser por transferencia, Yape o Plin. Durante la prueba gratis no se cobra nada.</p>
      )}

      {opened && createPortal(<RegisterModal isOpen={Boolean(selected)} onClose={() => setSelected(null)} selectedPlan={selected as never} />, document.body)}
    </div>
  );
}
