'use client';

import { useEffect, useRef, useState } from 'react';
import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { ArrowLeft, ArrowRight, Check, FlaskConical, Send } from 'lucide-react';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import BackLink from '@/app/components/common/BackLink';
import Button from '@/app/components/common/Button';
import DateField from '@/app/components/common/DateField';
import OptionCard from '@/app/components/common/OptionCard';
import SectionTitle from '@/app/components/common/SectionTitle';
import TimeField from '@/app/components/common/TimeField';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError, todayISO } from '@/features/appointments/appointments';
import { conditionText } from '@/features/automations/flows';
import { newKey, unitMoney } from '@/features/wallet/wallet';
import { useLoad } from '@/hooks/useLoad';
import { api } from '@/lib/axios';
import CostSummary from './CostSummary';
import WizardAudience, { AudienceCount } from './WizardAudience';
import WizardMessage from './WizardMessage';
import { CHANNEL_LABELS, channelsOf, type Audience, type Campaign, type CampaignChannel, type CampaignOptions } from '../campaigns';
import { WIZARD_STEPS, audiencePayload, campaignPayload, draftFrom, emptyDraft, goalName, groupReady, messagePayload, pays, stepProblem, type WizardDraft } from '../wizard';

interface Loaded {
  options: CampaignOptions;
  campaign: Campaign | null;
  templates: { name: string; language: string; body: string }[];
}

const LAST = WIZARD_STEPS.length - 1;

const initialDraft = (options: CampaignOptions, campaign: Campaign | null, query: URLSearchParams): WizardDraft => {
  if (campaign) return draftFrom(campaign, options);
  const goal = options.goals.find((g) => g.key === query.get('objetivo'));
  const group = options.groups.find((g) => g.key === query.get('grupo'));
  const channel = query.get('canal');
  const chosen = goal ?? (group ? options.goals.find((g) => g.key === 'custom') : undefined);

  return {
    ...emptyDraft(options),
    ...(chosen ? { goal: chosen.key, group: chosen.group, name: goalName(chosen) } : {}),
    ...(group ? { group: group.key } : {}),
    ...(channel === 'whatsapp' || channel === 'both' || channel === 'email' ? { channel: channel as CampaignChannel } : {}),
  };
};

export default function CampaignWizard({ id }: { id?: string }) {
  const router = useRouter();
  const search = useSearchParams();
  const [query] = useState(() => new URLSearchParams(search.toString()));
  const [draft, setDraft] = useState<WizardDraft | null>(null);
  const { data, error: loadError, loading, reload } = useLoad<Loaded>(
    () => Promise.all([
      api.get<CampaignOptions>('/campaigns/options'),
      id ? api.get<Campaign>(`/campaigns/${id}`) : null,
    ]).then(([options, campaign]) => {
      setDraft(initialDraft(options.data, campaign?.data ?? null, query));
      return { options: options.data, campaign: campaign?.data ?? null, templates: options.data.wa_templates };
    }),
    [id],
    (err) => apiError(err, 'No se pudo abrir la campaña.'),
  );
  const [savedId, setSavedId] = useState<string | null>(id ?? null);
  const [step, setStep] = useState(0);
  const [reached, setReached] = useState(id ? LAST : 0);
  const [counted, setCounted] = useState<{ key: string; audience: Audience | null }>({ key: '', audience: null });
  const [recount, setRecount] = useState(0);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const sendKey = useRef(newKey());
  const heading = useRef<HTMLHeadingElement>(null);

  const options = data?.options ?? null;
  const scheduled = data?.campaign?.status === 'scheduled';

  const audienceKey = draft && options && groupReady(draft, options) ? JSON.stringify(audiencePayload(draft, options)) : '';

  const countKey = audienceKey && `${recount}|${audienceKey}`;
  const counting = countKey !== '' && counted.key !== countKey;
  const audience = countKey === '' ? null : counted.audience;

  useEffect(() => {
    if (!countKey) return;
    let current = true;
    const timer = setTimeout(() => {
      api.post<Audience>('/campaigns/audience', JSON.parse(countKey.slice(countKey.indexOf('|') + 1)))
        .then((res) => current && setCounted({ key: countKey, audience: res.data }))
        .catch(() => current && setCounted({ key: countKey, audience: null }));
    }, 300);
    return () => { current = false; clearTimeout(timer); };
  }, [countKey]);

  if (!draft || !options) {
    return loading || (data && !draft) ? <p className="py-10 text-center text-sm text-slate-500" role="status">Abriendo la campaña…</p> : (
      <div className="space-y-4">
        <BackLink href="/campaigns">Campañas</BackLink>
        <ErrorAlert message={loadError || 'No se pudo abrir la campaña.'} />
        <Button type="button" variant="secondary" onClick={() => reload()}>Reintentar</Button>
      </div>
    );
  }

  if (data?.campaign && !data.campaign.editable) {
    return (
      <div className="space-y-4">
        <BackLink href={`/campaigns/${data.campaign.id}`}>Ver la campaña</BackLink>
        <ErrorAlert message="Esta campaña ya salió o se canceló: no se puede cambiar. Puedes duplicarla desde su página." />
      </div>
    );
  }

  const change = (changes: Partial<WizardDraft>) => { setNotice(''); setError(''); setDraft((current) => (current ? { ...current, ...changes } : current)); };
  const goTo = (next: number) => {
    setStep(next);
    setReached((r) => Math.max(r, next));
    requestAnimationFrame(() => heading.current?.focus());
  };

  const store = async (send: 'draft' | 'now' | 'scheduled', expected?: string): Promise<Campaign> => {
    const payload = campaignPayload(draft, options, send, expected);
    const res = savedId
      ? await api.put<Campaign>(`/campaigns/${savedId}`, payload)
      : await api.post<Campaign>('/campaigns', payload, { headers: { 'Idempotency-Key': sendKey.current } });
    if (!savedId) {
      setSavedId(res.data.id);
      sendKey.current = newKey();
      window.history.replaceState(null, '', `/campaigns/${res.data.id}/edit`);
    }
    return res.data;
  };

  const saveDraft = async (then?: () => void) => {
    const problem = then ? stepProblem(step, draft, options) : '';
    if (problem) {
      setError(problem);
      return;
    }
    try {
      setError('');
      if (!scheduled) {
        setSaving(true);
        await store('draft');
        if (!then) setNotice('Borrador guardado.');
      }
      then?.();
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar el borrador.'));
    } finally {
      setSaving(false);
    }
  };

  const problems = WIZARD_STEPS.map((_, index) => stepProblem(index, draft, options));
  const pending = problems.findIndex((p) => p !== '');
  const quota = Object.values(audience?.quota ?? {}).find((q) => q && !q.enough);
  const now = draft.when === 'now';
  const email = audience?.quotes.email;
  const short = Boolean(email && !email.enough);
  const total = audience?.eligible ?? 0;
  const channelOff = (channelsOf(draft.channel).includes('email') && options.email.state === 'none') || (channelsOf(draft.channel).includes('whatsapp') && ['none', 'not_ready'].includes(options.whatsapp.state));
  const canSend = pending === -1 && total > 0 && !counting && !channelOff && !(now && (short || quota));

  const send = async () => {
    try {
      setSaving(true);
      setError('');
      const campaign = await store(now ? 'now' : 'scheduled', now && email?.billing === 'wallet' ? email.total : undefined);
      router.push(`/campaigns/${campaign.id}`);
    } catch (err) {
      const code = (err as { response?: { data?: { code?: string } } }).response?.data?.code;
      setError(code === 'QUOTE_CHANGED' ? 'El costo cambió mientras revisabas. No se envió nada: mira el costo nuevo y confirma otra vez.' : apiError(err, 'No se pudo enviar la campaña.'));
      setRecount((n) => n + 1);
      setSaving(false);
    }
  };

  const test = async (variant: 'a' | 'b') => {
    try {
      setSaving(true);
      setError('');
      setNotice('');
      const res = await api.post<{ message: string }>('/campaigns/test', { ...messagePayload(draft), variant });
      setNotice(res.data.message);
    } catch (err) {
      setError(apiError(err, 'No se pudo enviar la prueba.'));
    } finally {
      setSaving(false);
    }
  };

  const summary: [string, number, string][] = [
    ['Objetivo', 0, options.goals.find((g) => g.key === draft.goal)?.label ?? '—'],
    ['A quién', 1, [options.groups.find((g) => g.key === draft.group)?.label, ...draft.conditions.map((c) => conditionText(c, options.conditions))].filter(Boolean).join(' · ')],
    ['Mensaje', 2, `${CHANNEL_LABELS[draft.channel]}${draft.subject && draft.channel !== 'whatsapp' ? ` · ${draft.subject}` : ''}${draft.testing ? ' · dos versiones' : ''}`],
    ['Cuándo', 3, now ? 'Ahora' : `${new Date(`${draft.date}T00:00`).toLocaleDateString('es-PE', { weekday: 'long', day: 'numeric', month: 'long' })}, ${draft.time}`],
  ];

  return (
    <div className="mb-8 space-y-6" data-campaign-wizard data-step={step + 1}>
      <BackLink href="/campaigns">Campañas</BackLink>

      <ol className="flex flex-wrap gap-2" aria-label="Pasos de la campaña">
        {WIZARD_STEPS.map((label, index) => (
          <li key={label}>
            <button type="button" disabled={index > reached || saving} aria-current={index === step ? 'step' : undefined} onClick={() => (index > step ? saveDraft(() => goTo(index)) : goTo(index))}
              className={`inline-flex items-center gap-2 rounded-full border px-3.5 py-2 text-xs font-bold transition-colors disabled:opacity-50 ${index === step ? 'border-brand bg-brand text-white' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'}`}>
              {index < reached && index !== step && problems[index] === '' ? <Check size={14} /> : <span>{index + 1}</span>} {label}
            </button>
          </li>
        ))}
      </ol>

      <section className="space-y-6 rounded-2xl border border-slate-200 bg-white p-4 sm:p-6">
        <h1 ref={heading} tabIndex={-1} className="text-xl font-extrabold text-brand-ink focus:outline-none">
          {['¿Para qué es la campaña?', '¿A quién le escribes?', '¿Qué les dices?', '¿Cuándo sale?', 'Revisa antes de enviar'][step]}
        </h1>

        {step === 0 && (
          <div className="space-y-5">
            <div role="radiogroup" aria-label="Objetivo" className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
              {options.goals.map((goal) => (
                <OptionCard key={goal.key} type="button" role="radio" aria-checked={draft.goal === goal.key} selected={draft.goal === goal.key} data-goal={goal.key} className="rounded-2xl border p-4 text-left transition-colors"
                  onClick={() => change({ goal: goal.key, group: goal.group, ...(draft.name === '' || options.goals.some((g) => goalName(g) === draft.name) ? { name: goalName(goal) } : {}) })}>
                  <span className="block text-sm font-bold text-slate-800">{goal.label}</span>
                  <span className="mt-1 block text-xs text-slate-600">{goal.hint}</span>
                  <span className="mt-2 block text-xs font-bold text-brand-ink">{goal.count} {goal.count === 1 ? 'persona' : 'personas'}</span>
                </OptionCard>
              ))}
            </div>
            <div className="max-w-xl">
              <label className={labelClass} htmlFor="campaign-name">Nombre de la campaña</label>
              <input id="campaign-name" maxLength={150} className={inputClass} value={draft.name} onChange={(e) => change({ name: e.target.value })} />
              <p className="mt-1 text-xs text-slate-500">Solo lo ve tu equipo.</p>
            </div>
          </div>
        )}

        {step === 1 && <WizardAudience draft={draft} options={options} audience={audience} counting={counting} onChange={change} />}
        {step === 2 && <WizardMessage draft={draft} options={options} templates={data?.templates ?? []} audience={audience} onChange={change} />}

        {step === 3 && (
          <div className="max-w-xl space-y-5">
            <div role="radiogroup" aria-label="Cuándo sale" className="grid grid-cols-2 gap-3">
              {([['now', 'Ahora'], ['later', 'Otro día u hora']] as const).map(([key, label]) => (
                <OptionCard key={key} type="button" role="radio" aria-checked={draft.when === key} selected={draft.when === key} data-when={key} onClick={() => change({ when: key })} className="rounded-xl border px-4 py-3 text-left text-sm font-bold text-slate-700">{label}</OptionCard>
              ))}
            </div>
            {!now && (
              <div className="grid grid-cols-2 gap-3" data-schedule-fields>
                <div><span className={labelClass}>Día</span><DateField ariaLabel="Día del envío" value={draft.date} min={todayISO()} onChange={(date) => change({ date })} /></div>
                <div><span className={labelClass}>Hora</span><TimeField ariaLabel="Hora del envío" value={draft.time} onChange={(time) => change({ time })} /></div>
              </div>
            )}
            {options.best_hour && (
              <p className="rounded-xl bg-brand-tint px-4 py-3 text-sm text-slate-700" data-best-hour>
                En tus últimas {options.best_hour.campaigns} campañas, la mayor parte leyó los mensajes de las {options.best_hour.hour}.{' '}
                {(now || draft.time !== options.best_hour.hour) && <button type="button" className="font-bold text-brand-accent hover:text-brand-ink" onClick={() => change({ when: 'later', time: options.best_hour!.hour })}>Usar esa hora</button>}
              </p>
            )}
            <p className="text-xs text-slate-500" data-promotions-hours>Las promociones salen de {options.hours.from}:00 a {options.hours.until}:00. Si la envías ahora y ya pasó esa hora, los mensajes esperan hasta las {options.hours.from}:00.{!now && ' El grupo y el costo se calculan de nuevo al momento de salir.'}</p>
          </div>
        )}

        {step === LAST && (
          <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
            <div className="space-y-6 lg:col-span-2">
              <dl className="divide-y divide-slate-100 rounded-2xl border border-slate-200">
                {summary.map(([label, index, value]) => (
                  <div key={label} className="flex items-start justify-between gap-3 px-4 py-3">
                    <div className="min-w-0"><dt className="text-xs font-semibold text-slate-500">{label}</dt><dd className="break-words text-sm font-semibold text-slate-800">{value}</dd>{problems[index] && <dd className="text-xs font-semibold text-amber-800">{problems[index]}</dd>}</div>
                    <button type="button" className="text-xs font-bold text-brand-accent hover:text-brand-ink" aria-label={`Cambiar ${label.toLowerCase()}`} onClick={() => goTo(index)}>Cambiar</button>
                  </div>
                ))}
              </dl>
              <CostSummary quotes={audience?.quotes} />
              {quota && <p className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800" data-quota-shortage>{`No alcanza: necesita ${quota.needed} ${quota.label} y a tu plan le quedan ${quota.remaining} este mes. Elige un grupo más chico, espera al próximo mes o cambia de plan.`}</p>}
              {now && audience?.whatsapp_note && <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900" data-whatsapp-note>{audience.whatsapp_note}</p>}
              {channelOff && <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">Antes de enviarla, conecta el canal en <Link href="/settings" className="font-bold underline">Configuración</Link>.</p>}
              {(audience?.channels.email?.eligible ?? 0) > options.volume_warning && <p className="text-xs text-slate-600">Es un envío grande: algunos servicios de correo limitan cuántos mensajes salen por día. Lo que no salga queda con error y se puede reintentar.</p>}
              <section className="space-y-2" data-send-test>
                <SectionTitle>Mírala primero en tu correo o celular</SectionTitle>
                <div className="flex flex-wrap gap-2">
                  {(draft.testing ? (['a', 'b'] as const) : (['a'] as const)).map((variant) => (
                    <Button key={variant} type="button" variant="secondary" disabled={saving || problems[2] !== ''} onClick={() => test(variant)} className="inline-flex items-center gap-2 disabled:opacity-50"><FlaskConical size={16} /> {draft.testing ? `Enviarme la versión ${variant.toUpperCase()}` : 'Enviarme una prueba'}</Button>
                  ))}
                </div>
                {draft.channel !== 'email' && <p className="text-xs text-slate-500">Meta puede cobrarte la prueba por WhatsApp.</p>}
              </section>
            </div>
            <AudienceCount audience={audience} counting={counting} options={options} recentDays={draft.recentDays} />
          </div>
        )}

        <ErrorAlert message={error} />
        <SuccessAlert message={notice} />

        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-4">
          <Button type="button" variant="secondary" disabled={step === 0 || saving} onClick={() => goTo(step - 1)} className="inline-flex items-center gap-2 disabled:opacity-50"><ArrowLeft size={16} /> Atrás</Button>
          <div className="flex flex-wrap items-center gap-3">
            {!scheduled && <Button type="button" variant="secondary" data-save-draft disabled={saving || draft.name.trim() === '' || !groupReady(draft, options)} onClick={() => saveDraft()} className="disabled:opacity-50">Guardar borrador</Button>}
            {step < LAST ? (
              <Button type="button" variant="primary" data-next disabled={saving} onClick={() => saveDraft(() => goTo(step + 1))} className="inline-flex items-center gap-2">{saving ? 'Guardando...' : 'Siguiente'} <ArrowRight size={16} /></Button>
            ) : (
              <button type="button" data-submit disabled={saving || !canSend} onClick={send} className="inline-flex items-center gap-2 rounded-xl bg-cta px-5 py-2.5 text-sm font-bold text-cta-on shadow-sm transition-colors hover:bg-cta-hover disabled:opacity-50">
                <Send size={16} /> {saving ? 'Un momento...' : !now ? (scheduled ? 'Guardar cambios' : 'Programar') : pays(email) ? `Enviar por ${unitMoney(email!.total, email!.currency)}` : `Enviar a ${total}`}
              </button>
            )}
          </div>
        </div>
      </section>
    </div>
  );
}
