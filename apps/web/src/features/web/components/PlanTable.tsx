'use client';

import { useState } from 'react';
import { createPortal } from 'react-dom';
import dynamic from 'next/dynamic';
import type { PublicPlan } from '@/features/subscriptions/components/PlanCard';
import { freeMonthsLabel, yearlyFreeMonths, type WebPlan } from '../web';

const RegisterModal = dynamic(() => import('@/features/subscriptions/components/RegisterModal').then((mod) => mod.RegisterModal), { ssr: false });

const BARS = ['bg-green-brand', 'bg-amber-brand', 'bg-cta', 'bg-violet-brand'];
const LIMITS = [{ key: 'branches', label: 'Sedes' }, { key: 'professionals', label: 'Profesionales' }, { key: 'appointments_month', label: 'Citas al mes' }];

const money = (value: number) => value.toLocaleString('es-PE', { maximumFractionDigits: value % 1 ? 2 : 0, minimumFractionDigits: value % 1 ? 2 : 0 });

const amount = (plan: WebPlan, key: string) => {
  const value = plan.limits?.[key];
  if (value === undefined || value === null || value === 0) return 'No incluye';
  return value < 0 ? 'Sin límite' : value.toLocaleString('es-PE');
};

export default function PlanTable({ plans: list, allowSignup, showToggle = true, recommended, core, optional }: { plans: WebPlan[]; allowSignup: boolean; showToggle?: boolean; recommended?: string | null; core: string[]; optional: { key: string; name: string }[] }) {
  const modulesOf = (plan: WebPlan) => {
    const included = new Set(Object.values(plan.modules ?? {}).flat());
    return optional.filter((module) => included.has(module.key));
  };
  const hit = recommended ? list.some((plan) => plan.slug === recommended) : false;
  const plans = [...list].sort((a, b) => a.price_monthly - b.price_monthly);
  const star = plans.find((plan) => (hit ? plan.slug === recommended : plan.is_popular)) ?? null;
  const [cycle, setCycle] = useState<'monthly' | 'yearly'>('monthly');
  const [selected, setSelected] = useState<PublicPlan | null>(null);
  const [opened, setOpened] = useState(false);
  const best = plans.reduce((top, plan) => {
    const full = plan.price_monthly * 12;
    return full > 0 && plan.price_yearly > 0 ? Math.max(top, Math.round(((full - plan.price_yearly) / full) * 100)) : top;
  }, 0);
  const freeMonths = yearlyFreeMonths(plans);
  const offer = freeMonths > 0 ? `, ${freeMonthsLabel(freeMonths)}` : best > 0 ? `, ahorra hasta ${best} %` : '';

  const pick = (plan: PublicPlan) => {
    if (!allowSignup) {
      window.location.href = '/register';
      return;
    }
    setOpened(true);
    setSelected(plan);
  };

  const rows = plans.map((plan, index) => {
    const yearly = cycle === 'yearly' && plan.price_yearly > 0;
    const symbol = plan.currency_symbol ?? 'S/';
    const saving = yearly ? Math.max(0, Math.round(plan.price_monthly * 12 - plan.price_yearly)) : 0;
    const modules = modulesOf(plan);
    const previous = plans[index - 1];
    const before = previous ? modulesOf(previous) : [];
    const inherits = Boolean(previous) && before.every((module) => modules.includes(module));
    const names = (inherits ? modules.filter((module) => !before.includes(module)) : modules).map((module) => module.name);
    const trial = plan.trial_config?.has_trial !== false ? plan.trial_config?.trial_days ?? 0 : 0;

    return {
      plan,
      star: plan.id === star?.id,
      bar: BARS[index % BARS.length],
      header: (
        <>
          <span className="block text-xl font-semibold text-brand-ink">{plan.name}</span>
          <span className="block text-3xl font-semibold tracking-tight text-brand-ink whitespace-nowrap" data-plan-price={yearly ? plan.price_yearly : plan.price_monthly}>{symbol} {money(yearly ? plan.price_yearly : plan.price_monthly)}</span>
          <span className="block font-normal text-ink-muted">{yearly ? 'al año' : 'al mes'}</span>
          {yearly && saving > 0 && <span className="block font-semibold text-emerald-700" data-plan-saving>Ahorras {symbol} {money(saving)}</span>}
          {trial > 0 && <span className="block font-normal text-ink-muted">{trial} {trial === 1 ? 'día' : 'días'} gratis, sin tarjeta</span>}
          {hit && plan.id === star?.id && <span className="block mt-1 font-semibold text-brand-ink" data-plan-recommended>El plan que te conviene</span>}
        </>
      ),
      includes: (
        <>
          {inherits && <b className="block font-semibold text-brand-ink">Todo lo de {previous.name}{names.length > 0 ? ', más:' : ''}</b>}
          {(inherits ? names : [...core, ...names]).join(', ')}
        </>
      ),
      button: (
        <button type="button" onClick={() => pick(plan)} data-plan-pick={plan.slug} className={`min-h-12 rounded-lg border border-brand px-4 text-[15px] font-semibold cursor-pointer ${plan.id === star?.id ? 'bg-brand text-white hover:bg-brand-hover' : 'bg-white text-brand-ink hover:bg-slate-50'}`}>{trial > 0 ? 'Probar' : 'Elegir'} {plan.name}</button>
      ),
    };
  });

  return (
    <div className="space-y-6" data-pricing>
      {showToggle && plans.some((plan) => plan.price_yearly > 0) && (
        <div role="group" aria-label="Forma de pago" className="inline-flex max-w-full rounded-lg border border-slate-300 bg-white overflow-hidden" data-cycle-toggle>
          {(['monthly', 'yearly'] as const).map((value) => (
            <button key={value} type="button" aria-pressed={cycle === value} data-cycle={value} onClick={() => setCycle(value)} className={`min-h-12 px-4 text-[15px] font-semibold cursor-pointer ${cycle === value ? 'bg-brand text-white' : 'bg-white text-brand-ink hover:bg-slate-50'}`}>
              {value === 'monthly' ? 'Pago mensual' : `Pago anual${offer}`}
            </button>
          ))}
        </div>
      )}

      <div className="hidden lg:block rounded-3xl border border-slate-200 bg-white overflow-hidden" data-plan-table>
        <table className="w-full table-fixed text-left text-base">
          <caption className="sr-only">Planes con su precio y lo que incluyen</caption>
          <thead>
            <tr>
              <th scope="col" className="w-[18%] p-6"><span className="sr-only">Detalle</span></th>
              {rows.map((row) => <th key={row.plan.id} scope="col" data-plan-card={row.plan.name} className={`relative align-top p-6 pt-8 ${row.star ? 'bg-brand-tint' : ''}`}><span className={`absolute inset-x-0 top-0 h-2 ${row.bar}`} aria-hidden="true" />{row.header}</th>)}
            </tr>
          </thead>
          <tbody>
            {LIMITS.map((limit) => (
              <tr key={limit.key} className="border-t border-slate-200">
                <th scope="row" className="px-6 py-4 font-medium text-brand-ink">{limit.label}</th>
                {rows.map((row) => <td key={row.plan.id} className={`px-6 py-4 ${row.star ? 'bg-brand-tint' : ''}`}>{amount(row.plan, limit.key)}</td>)}
              </tr>
            ))}
            <tr className="border-t border-slate-200">
              <th scope="row" className="px-6 py-4 align-top font-medium text-brand-ink">Qué incluye</th>
              {rows.map((row) => <td key={row.plan.id} data-plan-includes className={`px-6 py-4 align-top leading-relaxed text-ink-soft ${row.star ? 'bg-brand-tint' : ''}`}>{row.includes}</td>)}
            </tr>
            <tr className="border-t border-slate-200">
              <td className="p-6" />
              {rows.map((row) => <td key={row.plan.id} className={`px-6 py-6 ${row.star ? 'bg-brand-tint' : ''}`}>{row.button}</td>)}
            </tr>
          </tbody>
        </table>
      </div>

      <ul className="lg:hidden grid grid-cols-1 sm:grid-cols-2 gap-4" data-plan-list>
        {rows.map((row) => (
          <li key={row.plan.id} className={`flex flex-col rounded-3xl border border-slate-200 overflow-hidden ${row.star ? 'bg-brand-tint' : 'bg-white'}`}>
            <span className={`block h-2 ${row.bar}`} aria-hidden="true" />
            <div className="flex flex-1 flex-col gap-4 p-5">
              <h3>{row.header}</h3>
              <dl className="divide-y divide-slate-300/60">
                {LIMITS.map((limit) => <div key={limit.key} className="flex justify-between gap-3 py-2"><dt className="text-ink-soft">{limit.label}</dt><dd className="font-semibold text-brand-ink">{amount(row.plan, limit.key)}</dd></div>)}
              </dl>
              <p className="flex-1 leading-relaxed text-ink-soft">{row.includes}</p>
              {row.button}
            </div>
          </li>
        ))}
      </ul>

      {cycle === 'yearly' && <p className="text-ink-soft" data-yearly-note>{freeMonths > 0 && <strong className="font-semibold text-brand-ink">Pagas {12 - freeMonths} meses y usas 12. </strong>}El pago anual se hace por adelantado y también puede ser por transferencia, Yape o Plin. Durante la prueba gratis no se cobra nada.</p>}

      {opened && createPortal(<RegisterModal isOpen={Boolean(selected)} onClose={() => setSelected(null)} selectedPlan={selected as never} />, document.body)}
    </div>
  );
}
