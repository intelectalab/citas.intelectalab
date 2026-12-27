'use client';

import { useState, useEffect } from 'react';
import Link from 'next/link';
import { api } from '@/lib/axios';
import type { PlanesSchemas, PlataformaSchemas, SitioSchemas } from '@/types/panel';
import { ArrowRight, DoorClosed, Mail } from 'lucide-react';
import { RegisterModal } from '@/features/subscriptions/components/RegisterModal';
import SiteImage from '@/features/web/components/SiteImage';
import { usePlatform } from '@/hooks/usePlatform';
import { withProductLogo } from '@/lib/brand';
import PlanCard, { type PublicPlan as Plan } from '@/features/subscriptions/components/PlanCard';

type Proposal = SitioSchemas['WebProposal'] & { token: string };

const PROPOSAL_NOTICE: Record<'used' | 'expired' | 'changed', string> = {
  used: 'Esta propuesta ya se usó para crear una cuenta. Si es tuya, inicia sesión.',
  expired: 'Esta propuesta ya venció. Puedes registrarte con los precios de hoy o pedir una nueva.',
  changed: 'El precio de ese plan cambió después de enviarte la propuesta. Pide una nueva o regístrate con los precios de hoy.',
};

export default function RegisterPage() {
  const { platform } = usePlatform();
  const brand = withProductLogo(platform.look.brand, platform.product_name);
  const [photo, setPhoto] = useState<SitioSchemas['SiteImagePublic'] | null>(null);
  const [plans, setPlans] = useState<Plan[]>([]);
  const [selectedPlan, setSelectedPlan] = useState<Plan | null>(null);
  const [isModalOpen, setIsModalOpen] = useState(false);
  const [signupOpen, setSignupOpen] = useState<boolean | null>(null);
  const [supportEmail, setSupportEmail] = useState<string | null>(null);
  const [proposal, setProposal] = useState<Proposal | null>(null);

  useEffect(() => {
    api.get<PlanesSchemas['SaaSPlan'][]>('/plans')
      .then((res) => {
        setPlans(res.data);
        const wanted = new URLSearchParams(window.location.search).get('plan');
        const match = wanted ? res.data.find((plan) => plan.slug === wanted || plan.id === wanted) : null;
        const token = new URLSearchParams(window.location.search).get('propuesta');
        if (token && /^[A-Za-z0-9]{40}$/.test(token)) {
          api.get<SitioSchemas['WebProposal']>(`/web/proposals/${token}`).then(({ data }) => {
            setProposal({ ...data, token });
            const offered = data.state === 'valid' ? res.data.find((plan) => plan.id === data.plan_id) : null;
            if (offered) {
              setSelectedPlan(offered);
              setIsModalOpen(true);
            }
          }).catch(() => undefined);
        }
        if (match) {
          setSelectedPlan(match);
          setIsModalOpen(true);
        }
      })
      .catch((err) => {
        console.error('Error al cargar planes:', err);
      });
  }, []);

  useEffect(() => {
    api.get<PlataformaSchemas['PlatformPublic']>('/platform')
      .then((res) => {
        setSignupOpen(res.data.allow_tenant_signup !== false);
        setSupportEmail(res.data.support_email ?? null);
      })
      .catch(() => setSignupOpen(true));
  }, []);

  useEffect(() => {
    api.get<SitioSchemas['SiteData']>('/web/site').then((res) => setPhoto(res.data.images?.registro ?? null)).catch(() => undefined);
  }, []);

  const handleSelectPlan = (plan: Plan) => {
    setSelectedPlan(plan);
    setIsModalOpen(true);
  };

  return (
    <div className="min-h-screen bg-white text-ink font-sans grid grid-cols-1 xl:grid-cols-[minmax(0,1fr)_26rem]">
      <main className="max-w-5xl w-full mx-auto self-center space-y-8 px-4 py-8 sm:p-10">
        <Link href="/" className="inline-block" aria-label={`${platform.product_name}, inicio`}>{brand.logo_url ? <img src={brand.logo_url} alt={platform.product_name} className="h-10 max-w-48 object-contain" /> : <span className="text-xl font-semibold text-brand-ink">{platform.product_name}</span>}</Link>

        {signupOpen === false ? (
          <div className="max-w-xl mx-auto text-center space-y-4 py-8">
            <span className="inline-flex p-4 rounded-2xl bg-amber-50 border border-amber-200 text-amber-600">
              <DoorClosed className="w-8 h-8" />
            </span>
            <h1 className="text-3xl font-semibold text-brand-ink tracking-tight">
              El registro está cerrado por ahora
            </h1>
            <p className="text-slate-500 text-sm font-medium leading-relaxed">
              En este momento no estamos recibiendo empresas nuevas desde esta página. Si ya tienes una cuenta, puedes iniciar sesión como siempre.
            </p>
            {supportEmail && (
              <p className="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-slate-50 border border-slate-200 text-sm font-semibold text-brand-ink">
                <Mail className="w-4 h-4 text-brand-accent" />
                Escríbenos a <a href={`mailto:${supportEmail}`} className="text-brand-accent hover:underline">{supportEmail}</a> y creamos tu cuenta.
              </p>
            )}
            <div>
              <Link
                href="/login"
                className="inline-flex items-center gap-2 bg-brand hover:bg-brand-hover text-white font-bold py-2.5 px-5 rounded-xl text-xs transition-all shadow-sm"
              >
                Ir a iniciar sesión <ArrowRight className="w-3.5 h-3.5 text-brand-soft" />
              </Link>
            </div>
          </div>
        ) : (
          <>
        <div className="space-y-2.5 max-w-2xl">
          <h1 className="text-4xl sm:text-5xl font-semibold leading-tight text-brand-ink tracking-tight text-balance">Elige tu plan y crea tu cuenta</h1>
          <p className="text-lg text-ink-soft">Después te pedimos los datos de tu negocio, paso a paso. Puedes cambiar de plan cuando quieras.</p>
        </div>

        {proposal && proposal.state !== 'valid' && <p role="status" data-proposal-notice className="max-w-2xl mx-auto text-sm text-center font-semibold text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3">{PROPOSAL_NOTICE[proposal.state]}</p>}

        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6 pt-2">
          {plans.map((plan) => (
            <PlanCard key={plan.id} plan={plan} onSelect={handleSelectPlan} />
          ))}
        </div>

          </>
        )}

        <div className="text-ink-soft pt-5 border-t border-slate-200">
          ¿Ya tienes una cuenta registrada?{' '}
          <Link href="/login" className="font-semibold text-brand-ink underline underline-offset-4">
            Iniciar sesión
          </Link>
        </div>
      </main>
      {photo?.url && <div className="hidden xl:block relative" data-register-photo><SiteImage image={photo} sizes="26rem" className="sticky top-0 h-screen w-full" /></div>}

      <RegisterModal
        isOpen={isModalOpen}
        onClose={() => setIsModalOpen(false)}
        selectedPlan={selectedPlan}
        proposal={proposal && proposal.state === 'valid' && proposal.plan_id === selectedPlan?.id ? proposal : null}
      />
    </div>
  );
}