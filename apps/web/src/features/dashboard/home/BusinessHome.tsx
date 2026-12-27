'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import Link from 'next/link';
import { CalendarPlus, Loader2, ShoppingCart } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import { refreshMenuPending } from '@/hooks/useMenuPending';
import { ErrorAlert } from '@/app/components/common/Alert';
import OnboardingCard from '@/features/onboarding/OnboardingCard';
import { apiError } from '@/features/appointments/appointments';
import { useAppointmentPanels } from '@/features/appointments/components/useAppointmentPanels';
import { BlockMyTimeButton } from '../MyDay';
import GrowView from './GrowView';
import HomeBand from './HomeBand';
import MoreCards from './MoreCards';
import ProgressView from './ProgressView';
import TodayView from './TodayView';
import { hideOpportunity, hiddenOpportunities, markOfferSeen } from './hidden';
import { outlineClass, type HomeData, type HomeGrowth } from './shared';

const EVERY = 60000;
const bandButton = 'inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-lg text-sm font-bold transition-colors cursor-pointer';
const bandOutline = `${bandButton} border border-pure/50 text-pure hover:bg-pure/10`;

type View = 'today' | 'grow' | 'progress';

export default function BusinessHome() {
  const { user, can, hasModule } = useAuth();
  const vocab = useVocabulary();
  const [data, setData] = useState<HomeData | null>(null);
  const [growth, setGrowth] = useState<HomeGrowth | null>(null);
  const [error, setError] = useState('');
  const [growthError, setGrowthError] = useState('');
  const [view, setView] = useState<View>('today');
  const [hidden, setHidden] = useState<string[]>(() => hiddenOpportunities(user?.id));
  const asked = useRef(0);

  const load = useCallback(() => {
    const turn = ++asked.current;
    api.get<HomeData>('/home')
      .then((res) => { if (turn === asked.current) { setData(res.data); setError(''); } })
      .catch((err) => { if (turn === asked.current) setError(apiError(err, 'No se pudo cargar tu inicio.')); });
  }, []);

  const loadGrowth = useCallback(() => {
    setGrowthError('');
    api.get<HomeGrowth>('/home/growth').then((res) => setGrowth(res.data)).catch((err) => setGrowthError(apiError(err, 'No se pudo cargar esta vista.')));
  }, []);

  const changed = useCallback(() => { load(); refreshMenuPending(); }, [load]);
  const { openNew, openDetail, openRecord, panels } = useAppointmentPanels(changed);

  useEffect(() => {
    const visible = () => { if (document.visibilityState !== 'hidden') load(); };
    visible();
    const timer = window.setInterval(visible, EVERY);
    document.addEventListener('visibilitychange', visible);
    return () => {
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange', visible);
    };
  }, [load]);

  useEffect(() => {
    if (view === 'grow' && growth?.opportunities.some((item) => item.key === 'growth_offer')) markOfferSeen(user?.id);
  }, [view, growth, user?.id]);

  const choose = (next: View) => {
    setView(next);
    if (next !== 'today' && !growth) loadGrowth();
  };

  const own = data?.scope === 'own';
  const count = (data?.opportunities ?? []).filter((key) => !hidden.includes(key)).length;
  const tabs: { id: View; label: string }[] = data?.opportunities
    ? [{ id: 'today', label: 'Hoy' }, { id: 'grow', label: `Vender más${count > 0 ? ` (${count})` : ''}` }, ...(data.progress ? [{ id: 'progress' as const, label: 'Cómo voy' }] : [])]
    : [];
  const current = tabs.some((tab) => tab.id === view) ? view : 'today';

  const actions = data && (
    <>
      {data.agenda && can('agenda.create') && (
        <button type="button" data-action="new-appointment" onClick={() => openNew()} className={`${bandButton} bg-cta text-cta-on hover:bg-cta-hover`}>
          <CalendarPlus className="w-4 h-4" /> Nueva cita
        </button>
      )}
      {!own && hasModule('pos') && can('pos.view') && (
        <Link href="/pos" data-action="new-sale" className={bandOutline}><ShoppingCart className="w-4 h-4" /> Nueva venta</Link>
      )}
      {own && data.my_day?.can_block && <BlockMyTimeButton onSaved={changed} className={bandOutline} />}
    </>
  );

  return (
    <div className="max-w-7xl mx-auto space-y-5 pb-10 font-sans text-ink" data-dashboard={data ? 'ready' : 'loading'} data-home-scope={data?.scope}>
      {error && <ErrorAlert message={error} />}

      {!data && !error && (
        <div className="min-h-[40vh] flex items-center justify-center gap-3 text-sm text-slate-600">
          <Loader2 className="w-5 h-5 text-brand-accent animate-spin" /> Cargando tu inicio...
        </div>
      )}

      {data && (
        <>
          <HomeBand data={data} name={user?.first_name?.trim() ?? ''} actions={actions} />
          {data.scope === 'admin' && <OnboardingCard />}

          {tabs.length > 0 && (
            <div className="flex w-full sm:w-fit gap-1 p-1 rounded-2xl bg-slate-200/70 overflow-x-auto" role="group" aria-label="Vistas del inicio">
              {tabs.map((tab) => (
                <button key={tab.id} type="button" data-home-tab={tab.id} aria-pressed={current === tab.id} onClick={() => choose(tab.id)} className={`flex-1 sm:flex-none px-3 sm:px-5 py-2 rounded-lg text-sm font-semibold whitespace-nowrap transition-colors cursor-pointer ${current === tab.id ? 'bg-brand text-pure' : 'text-slate-700 hover:text-brand-ink'}`}>
                  {tab.label}
                </button>
              ))}
            </div>
          )}

          {current === 'today' && <TodayView data={data} onOpen={openDetail} onOpenRecord={openRecord} onNew={openNew} onChanged={changed} />}
          {current !== 'today' && growthError && (
            <div className="space-y-3"><ErrorAlert message={growthError} /><button type="button" onClick={loadGrowth} className={outlineClass}>Volver a intentar</button></div>
          )}
          {current !== 'today' && !growth && !growthError && (
            <div className="min-h-[24vh] flex items-center justify-center gap-3 text-sm text-slate-600"><Loader2 className="w-5 h-5 text-brand-accent animate-spin" /> Cargando...</div>
          )}
          {current === 'grow' && growth && <GrowView data={growth} hidden={hidden} onHide={(key) => setHidden(hideOpportunity(user?.id, key))} />}
          {current === 'progress' && growth && <ProgressView data={growth} onChanged={loadGrowth} />}

          <MoreCards view={current} numbersHere={current === 'progress' || (current === 'today' && !data.progress)} />

          {!own && user?.tenant?.code && (
            <p className="text-xs text-slate-600">
              Código de empresa para el registro de tus {vocab.clients.toLowerCase()}: <span className="font-mono font-bold text-brand-ink tracking-widest">{user.tenant.code}</span>
            </p>
          )}
        </>
      )}

      {panels}
    </div>
  );
}
