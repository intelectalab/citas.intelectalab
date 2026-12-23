'use client';

import { useState, useEffect, useCallback } from 'react';
import { useRouter } from 'next/navigation';
import { Check, Building2, Loader2, Zap } from 'lucide-react';
import { api } from '@/lib/axios';
import type { FacturacionSchemas, PlanesSchemas } from '@/types/panel';
import { useAuth } from '@/hooks/useAuth';
import { ErrorAlert } from '@/app/components/common/Alert';
import LoadFailed from '@/app/components/common/LoadFailed';

type Plan = PlanesSchemas['SaaSPlan'];

const limitText = (value: number | null | undefined, one: string, many: string) => (value === null || value === undefined || value === -1 ? `${many.charAt(0).toUpperCase()}${many.slice(1)} sin límite` : value === 1 ? `1 ${one}` : `Hasta ${value} ${many}`);

interface PlanSelectionProps {
  isEmbedded?: boolean;
}

export default function PlanSelection({ isEmbedded = false }: PlanSelectionProps) {
  const router = useRouter();
  const { user, loading: authLoading, refetchUser } = useAuth();

  const [plans, setPlans] = useState<Plan[]>([]);
  const [loadingPlans, setLoadingPlans] = useState(true);
  const [submittingPlanId, setSubmittingPlanId] = useState<string | null>(null);
  const [billingCycle, setBillingCycle] = useState<'monthly' | 'yearly'>('monthly');

  const [loadFailed, setLoadFailed] = useState(false);
  const [error, setError] = useState('');

  const loadPlans = useCallback(() => {
    api.get<Plan[]>('/plans')
      .then((res) => {
        setPlans(Array.isArray(res.data) ? res.data : []);
        setLoadFailed(!Array.isArray(res.data));
      })
      .catch(() => setLoadFailed(true))
      .finally(() => setLoadingPlans(false));
  }, []);

  useEffect(() => { loadPlans(); }, [loadPlans]);

  const retryPlans = () => {
    setLoadingPlans(true);
    setLoadFailed(false);
    loadPlans();
  };

  const handleSelectPlan = async (plan: Plan) => {
    const currentToken = localStorage.getItem('auth_token');

    if (!currentToken) {
      router.push('/login');
      return;
    }

    setError('');
    setSubmittingPlanId(plan.id);
    try {
      const response = await api.post<FacturacionSchemas['BillingAction']>('/subscriptions/subscribe', {
        plan_id: plan.id,
        billing_cycle: billingCycle,
      });

      if ('checkout_url' in response.data) {
        window.location.href = response.data.checkout_url;
      } else if ('culqi' in response.data) {
        router.push('/companies?tab=plan');
      } else {
        await refetchUser();
        router.refresh();
      }
    } catch (err: any) {
      setError(err?.response?.data?.message || 'No se pudo elegir el plan. Inténtalo otra vez.');
    } finally {
      setSubmittingPlanId(null);
    }
  };

  if (authLoading) {
    return (
      <div className="flex flex-col items-center justify-center min-h-[300px] gap-3">
        <Loader2 className="w-8 h-8 text-brand-accent animate-spin" />
        <p className="text-xs font-semibold text-slate-500">Verificando estado de la cuenta...</p>
      </div>
    );
  }

  return (
    <div className={`bg-slate-50/50 rounded-3xl p-6 md:p-10 border border-slate-200/80 shadow-xs ${isEmbedded ? 'w-full' : ''}`}>
      <div className="text-center max-w-2xl mx-auto space-y-3 mb-8">
        <div className="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-brand-soft/20 text-brand-ink text-xs font-bold uppercase tracking-wider">
          <Zap className="w-3.5 h-3.5 text-brand-accent" />
          Planes y Membresías
        </div>
        <h2 className="text-3xl md:text-4xl font-extrabold text-brand-ink tracking-tight">
          Selecciona un plan para activar tu cuenta
        </h2>
        <p className="text-xs md:text-sm text-slate-500 font-medium">
          Elige la opción que mejor se adapte a tu empresa para acceder a todas las funciones del sistema.
        </p>

        <div className="pt-2 flex items-center justify-center gap-3 text-xs font-semibold">
          <span className={billingCycle === 'monthly' ? 'text-brand-ink' : 'text-slate-500'}>Facturación Mensual</span>
          <button
            type="button"
            onClick={() => setBillingCycle(prev => prev === 'monthly' ? 'yearly' : 'monthly')}
            className="w-12 h-6 bg-slate-200 rounded-full p-1 transition-colors relative"
          >
            <div className={`w-4 h-4 bg-brand rounded-full transition-transform ${billingCycle === 'yearly' ? 'translate-x-6' : 'translate-x-0'}`} />
          </button>
          <span className={billingCycle === 'yearly' ? 'text-brand-ink' : 'text-slate-500'}>Facturación Anual</span>
        </div>
      </div>

      {error && <div className="max-w-2xl mx-auto mb-6" data-plan-error><ErrorAlert message={error} /></div>}

      {loadingPlans ? (
        <div className="flex flex-col items-center justify-center py-12 gap-3">
          <Loader2 className="w-8 h-8 text-brand-accent animate-spin" />
          <p className="text-xs font-semibold text-slate-500">Cargando opciones de planes...</p>
        </div>
      ) : loadFailed ? (
        <LoadFailed what="los planes" onRetry={retryPlans} />
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
          {plans.map((plan) => {
            const price = billingCycle === 'monthly' ? plan.price_monthly : plan.price_yearly;
            const isLoading = submittingPlanId === plan.id;

            return (
              <div
                key={plan.id}
                className="bg-white rounded-2xl border border-slate-200/80 p-6 flex flex-col justify-between shadow-2xs hover:shadow-md transition-all duration-200 hover:border-brand-accent/50"
              >
                <div>
                  <div className="flex items-center justify-between mb-4">
                    <h3 className="text-lg font-bold text-brand-ink">{plan.name}</h3>
                    <div className="p-2 bg-slate-100 rounded-xl text-slate-600">
                      <Building2 className="w-4 h-4" />
                    </div>
                  </div>

                  <div className="mb-6">
                    <div className="flex items-baseline gap-1">
                      <span className="text-3xl font-black text-brand-ink">{plan.currency_symbol ?? 'S/'} {Math.floor(Number(price))}</span>
                      <span className="text-xs text-slate-500 font-medium">
                        /{billingCycle === 'monthly' ? 'mes' : 'año'}
                      </span>
                    </div>
                  </div>

                  <div className="space-y-3 pt-4 border-t border-slate-100">
                    <span className="text-[11px] font-bold text-slate-500 uppercase tracking-wider block">
                      Incluye
                    </span>
                    <ul className="space-y-2.5 text-xs text-slate-600">
                      <li className="flex items-center gap-2">
                        <Check className="w-4 h-4 text-emerald-500 shrink-0" />
                        <span>Acceso completo al sistema</span>
                      </li>
                      <li className="flex items-center gap-2">
                        <Check className="w-4 h-4 text-emerald-500 shrink-0" />
                        <span>Gestión de ventas y compras</span>
                      </li>
                      <li className="flex items-center gap-2">
                        <Check className="w-4 h-4 text-emerald-500 shrink-0" />
                        <span>{limitText(plan.limits.users, 'usuario', 'usuarios')}</span>
                      </li>
                      <li className="flex items-center gap-2">
                        <Check className="w-4 h-4 text-emerald-500 shrink-0" />
                        <span>{limitText(plan.limits.branches, 'sede', 'sedes')}</span>
                      </li>
                      {Boolean(plan.features.whatsapp_notifications) && (
                        <li className="flex items-center gap-2">
                          <Check className="w-4 h-4 text-emerald-500 shrink-0" />
                          <span>Notificaciones por WhatsApp</span>
                        </li>
                      )}
                    </ul>
                  </div>
                </div>

                <button
                  type="button"
                  disabled={isLoading || submittingPlanId !== null}
                  onClick={() => handleSelectPlan(plan)}
                  className="mt-8 w-full bg-brand hover:bg-brand-hover text-white font-bold py-3 px-4 rounded-xl text-xs transition-all flex items-center justify-center gap-2 shadow-sm disabled:opacity-50 cursor-pointer"
                >
                  {isLoading ? (
                    <>
                      <Loader2 className="w-4 h-4 animate-spin text-brand-soft" />
                      <span>Procesando...</span>
                    </>
                  ) : (
                    <>
                      <span>Contratar Plan</span>
                      <span className="text-brand-soft">→</span>
                    </>
                  )}
                </button>
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}