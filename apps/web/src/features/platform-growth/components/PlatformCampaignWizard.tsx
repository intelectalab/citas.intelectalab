'use client';

import { useEffect, useRef, useState } from 'react';
import { useRouter } from 'next/navigation';
import { ArrowLeft, ArrowRight, Check, FlaskConical, Loader2, Plus, Send, Users } from 'lucide-react';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import BackLink from '@/app/components/common/BackLink';
import Button from '@/app/components/common/Button';
import DateField from '@/app/components/common/DateField';
import OptionCard from '@/app/components/common/OptionCard';
import RichTextView from '@/app/components/common/RichTextView';
import SectionTitle from '@/app/components/common/SectionTitle';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import TimeField from '@/app/components/common/TimeField';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError, todayISO } from '@/features/appointments/appointments';
import ConditionFields from '@/features/automations/components/ConditionFields';
import { conditionText, emptyCondition, type ConditionField } from '@/features/automations/flows';
import { WIZARD_STEPS } from '@/features/campaigns/wizard';
import MessageFields from '@/features/messages/components/MessageFields';
import WhatsAppTemplateFields from '@/features/messages/components/WhatsAppTemplateFields';
import { unitMoney } from '@/features/wallet/wallet';
import { api } from '@/lib/axios';
import { CAMPAIGNS, CHANNELS, audienceOf, blankDraft, costLine, draftOf, goalTitle, payloadOf, people, problemAt, scheduledAt, variablesFor, type CampaignDraft, type Channel, type PlatformAudience, type PlatformCampaign, type PlatformCampaignOptions } from '../growth';
import SendingNotice from './SendingNotice';

const LAST = WIZARD_STEPS.length - 1;
const HEADINGS = ['¿Para qué es la campaña?', '¿A quién le escribes?', '¿Qué les dices?', '¿Cuándo sale?', 'Revisa antes de enviar'];

interface WizardProps {
  options: PlatformCampaignOptions;
  campaign: PlatformCampaign | null;
  goal?: string | null;
  onOptions: () => void;
}

function Count({ audience, counting }: { audience: PlatformAudience | null; counting: boolean }) {
  return (
    <aside className="h-fit space-y-3 rounded-2xl border border-slate-200 bg-brand-tint p-4" aria-live="polite" data-audience-count>
      <span className="flex items-center gap-2 text-xs font-semibold text-slate-600">{counting ? <Loader2 size={16} className="animate-spin" /> : <Users size={16} />} La recibirán</span>
      {audience ? (
        <>
          <p className="text-3xl font-extrabold text-brand-ink" data-eligible={audience.eligible}>{audience.eligible}</p>
          <p className="text-xs text-slate-600">de {people(audience.total)} del grupo</p>
          {audience.reasons.length > 0 && (
            <div className="space-y-1.5 border-t border-slate-200 pt-3">
              <p className="text-xs font-semibold text-slate-700">No la recibirán {audience.excluded}</p>
              <ul className="space-y-1.5">{audience.reasons.map((row) => <li key={row.reason} className="flex justify-between gap-3 text-xs text-slate-600"><span>{row.reason}</span><span className="font-bold">{row.total}</span></li>)}</ul>
            </div>
          )}
          <p className="border-t border-slate-200 pt-3 text-xs text-slate-600">Costo aproximado: <strong className="font-semibold text-slate-800">{costLine(audience)}</strong></p>
        </>
      ) : <p className="text-sm text-slate-600">{counting ? 'Contando…' : 'No se pudo contar. Revisa el grupo y las condiciones.'}</p>}
    </aside>
  );
}

export default function PlatformCampaignWizard({ options, campaign, goal, onOptions }: WizardProps) {
  const router = useRouter();
  const [draft, setDraft] = useState<CampaignDraft>(() => (campaign ? draftOf(campaign, options) : blankDraft(options, options.goals.find((g) => g.key === goal))));
  const [savedId, setSavedId] = useState(campaign?.id ?? null);
  const [step, setStep] = useState(0);
  const [reached, setReached] = useState(campaign ? LAST : 0);
  const [counted, setCounted] = useState<{ key: string; audience: PlatformAudience | null }>({ key: '', audience: null });
  const [recount, setRecount] = useState(0);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const heading = useRef<HTMLHeadingElement>(null);
  const scheduled = campaign?.status === 'scheduled';

  const countKey = `${recount}|${JSON.stringify(audienceOf(draft))}`;
  const counting = counted.key !== countKey;
  const audience = counted.audience;

  useEffect(() => {
    let current = true;
    const timer = setTimeout(() => {
      api.post<PlatformAudience>('/admin/platform-campaigns/audience', JSON.parse(countKey.slice(countKey.indexOf('|') + 1)))
        .then((res) => current && setCounted({ key: countKey, audience: res.data }))
        .catch(() => current && setCounted({ key: countKey, audience: null }));
    }, 300);
    return () => { current = false; clearTimeout(timer); };
  }, [countKey]);

  const about = options.groups.find((g) => g.key === draft.group)?.about ?? 'tenant';
  const fields = options.fields.filter((f) => f.about === about) as ConditionField[];
  const variables = variablesFor(options, about);
  const email = draft.channel === 'email';
  const templates = options.templates;

  const change = (changes: Partial<CampaignDraft>) => { setNotice(''); setError(''); setDraft((current) => ({ ...current, ...changes })); };

  const toGroup = (group: string) => {
    const next = options.groups.find((g) => g.key === group)?.about;
    change({ group, ...(next !== about ? { conditions: [] } : {}) });
  };

  const goTo = (next: number) => {
    setStep(next);
    setReached((r) => Math.max(r, next));
    requestAnimationFrame(() => heading.current?.focus());
  };

  const store = async (): Promise<string> => {
    if (savedId) {
      await api.put(`/admin/platform-campaigns/${savedId}`, payloadOf(draft));
      return savedId;
    }
    const { data } = await api.post<PlatformCampaign>('/admin/platform-campaigns', payloadOf(draft));
    setSavedId(data.id);
    window.history.replaceState(null, '', `${CAMPAIGNS}/${data.id}?editar=1`);
    return data.id;
  };

  const saveDraft = async (then?: () => void) => {
    const problem = then ? problemAt(step, draft, options) : '';
    if (problem) return setError(problem);
    try {
      setError('');
      if (!scheduled) {
        setSaving(true);
        await store();
        if (!then) setNotice('Borrador guardado.');
      }
      then?.();
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar el borrador.'));
    } finally {
      setSaving(false);
    }
  };

  const problems = WIZARD_STEPS.map((_, index) => problemAt(index, draft, options));
  const now = draft.when === 'now';
  const channelOff = !options.channels[draft.channel];
  const canSend = options.sending && !channelOff && !counting && (audience?.eligible ?? 0) > 0 && problems.every((p) => !p);

  const send = async () => {
    try {
      setSaving(true);
      setError('');
      const id = await store();
      await api.post(`/admin/platform-campaigns/${id}/send`, { expected_total: audience?.cost.total ?? '0', ...(now ? {} : { scheduled_at: scheduledAt(draft) }) });
      router.push(`${CAMPAIGNS}/${id}`);
    } catch (err) {
      setError(apiError(err, 'No se pudo enviar la campaña.'));
      setRecount((n) => n + 1);
      setSaving(false);
    }
  };

  const test = async (variant: 'a' | 'b') => {
    try {
      setSaving(true);
      setError('');
      setNotice('');
      const id = await store();
      setNotice((await api.post<{ message: string }>(`/admin/platform-campaigns/${id}/test`, { variant })).data.message);
    } catch (err) {
      setError(apiError(err, 'No se pudo enviar la prueba.'));
    } finally {
      setSaving(false);
    }
  };

  const summary: [string, number, string][] = [
    ['Objetivo', 0, options.goals.find((g) => g.key === draft.goal)?.label ?? '—'],
    ['A quién', 1, [options.groups.find((g) => g.key === draft.group)?.label, ...draft.conditions.map((c) => conditionText(c, fields))].filter(Boolean).join(' · ')],
    ['Mensaje', 2, `${CHANNELS[draft.channel]} · ${(email ? draft.subject : draft.template) || 'sin escribir'}${draft.testing ? ' · dos versiones' : ''}`],
    ['Cuándo', 3, now ? 'Ahora' : `${new Date(`${draft.date}T00:00`).toLocaleDateString('es-PE', { weekday: 'long', day: 'numeric', month: 'long' })}, ${draft.time}`],
  ];

  const sample = (text: string) => text.split('[Nombre]').join(audience?.sample?.name.split(' ')[0] ?? '[Nombre]').split('[Negocio]').join(audience?.sample?.business ?? '[Negocio]');
  const templateText = (name: string, language: string) => templates.find((t) => t.name === name && t.language === language)?.body;

  return (
    <div className="mb-8 space-y-6" data-platform-wizard data-step={step + 1}>
      <BackLink href={CAMPAIGNS}>Campañas</BackLink>
      <SendingNotice sending={options.sending} onChanged={onOptions} />

      <ol className="flex flex-wrap gap-2" aria-label="Pasos de la campaña">
        {WIZARD_STEPS.map((label, index) => (
          <li key={label}>
            <button type="button" disabled={index > reached || saving} aria-current={index === step ? 'step' : undefined} onClick={() => (index > step ? saveDraft(() => goTo(index)) : goTo(index))}
              className={`inline-flex items-center gap-2 rounded-full border px-3.5 py-2 text-xs font-bold transition-colors disabled:opacity-50 ${index === step ? 'border-brand bg-brand text-white' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'}`}>
              {index < reached && index !== step && !problems[index] ? <Check size={14} /> : <span>{index + 1}</span>} {label}
            </button>
          </li>
        ))}
      </ol>

      <section className="space-y-6 rounded-2xl border border-slate-200 bg-white p-4 sm:p-6">
        <h1 ref={heading} tabIndex={-1} className="text-xl font-extrabold text-brand-ink focus:outline-none">{HEADINGS[step]}</h1>

        {step === 0 && (
          <div className="space-y-5">
            <div role="radiogroup" aria-label="Objetivo" className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
              {options.goals.map((one) => (
                <OptionCard key={one.key} type="button" role="radio" aria-checked={draft.goal === one.key} selected={draft.goal === one.key} data-goal={one.key} className="rounded-2xl border p-4 text-left transition-colors"
                  onClick={() => change({ goal: one.key, group: one.group, conditions: one.conditions, ...(!draft.name || options.goals.some((g) => goalTitle(g) === draft.name) ? { name: goalTitle(one) } : {}) })}>
                  <span className="block text-sm font-bold text-slate-800">{one.label}</span>
                  <span className="mt-1 block text-xs text-slate-600">{one.hint}</span>
                  <span className="mt-2 block text-xs font-bold text-brand-ink">{people(one.count)}</span>
                </OptionCard>
              ))}
            </div>
            <div className="max-w-xl">
              <label className={labelClass} htmlFor="platform-campaign-name">Nombre de la campaña</label>
              <input id="platform-campaign-name" maxLength={150} className={inputClass} value={draft.name} onChange={(e) => change({ name: e.target.value })} />
              <p className="mt-1 text-xs text-slate-500">Solo lo ve tu equipo.</p>
            </div>
          </div>
        )}

        {step === 1 && (
          <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
            <div className="space-y-6 lg:col-span-2">
              <section className="space-y-3">
                <SectionTitle>A quién le llega</SectionTitle>
                <Select ariaLabel="Grupo" clearable={false} value={draft.group} options={options.groups.map((g) => ({ value: g.key, label: g.label }))} onChange={(e) => toGroup(String(e.target.value))} />
              </section>
              <section className="space-y-3" data-conditions>
                <SectionTitle>Condiciones</SectionTitle>
                <p className="text-xs text-slate-600">Opcional. Deben cumplirse todas. Puedes poner hasta {options.limits.conditions}.</p>
                {draft.conditions.map((condition, index) => (
                  <ConditionFields key={index} index={index} condition={condition} fields={fields}
                    onChange={(next) => change({ conditions: draft.conditions.map((c, i) => (i === index ? next : c)) })}
                    onRemove={() => change({ conditions: draft.conditions.filter((_, i) => i !== index) })} />
                ))}
                {draft.conditions.length < options.limits.conditions && <button type="button" data-add-condition onClick={() => change({ conditions: [...draft.conditions, emptyCondition(fields)] })} className="inline-flex items-center gap-1.5 text-xs font-bold text-brand-accent hover:text-brand-ink"><Plus size={14} /> Agregar una condición</button>}
              </section>
              <section className="space-y-3" data-exclusions>
                <SectionTitle>A quién no le llega</SectionTitle>
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 px-3 py-2.5">
                  <span className="text-sm text-slate-700">Quienes recibieron otra promoción en los últimos</span>
                  <span className="w-32"><Select ariaLabel="Días desde la última promoción" clearable={false} value={draft.recentDays} options={options.recent_days.map((d) => ({ value: d, label: `${d} días` }))} onChange={(e) => change({ recentDays: Number(e.target.value) })} /></span>
                </div>
                <p className="text-xs text-slate-600">Quienes no aceptaron promociones nunca la reciben. Eso no se puede cambiar.</p>
              </section>
            </div>
            <Count audience={audience} counting={counting} />
          </div>
        )}

        {step === 2 && (
          <div className="grid grid-cols-1 gap-6 lg:grid-cols-5">
            <div className="space-y-6 lg:col-span-3">
              <section className="space-y-3">
                <SectionTitle>Por dónde sale</SectionTitle>
                <div role="radiogroup" aria-label="Por dónde sale" className="grid grid-cols-2 gap-2">
                  {(Object.keys(CHANNELS) as Channel[]).map((key) => <OptionCard key={key} type="button" role="radio" aria-checked={draft.channel === key} selected={draft.channel === key} data-channel={key} onClick={() => change({ channel: key })} className="rounded-xl border px-3 py-2.5 text-left text-sm font-bold text-slate-700 transition-colors">{CHANNELS[key]}</OptionCard>)}
                </div>
                {channelOff && <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900" data-channel-off>{email ? 'El correo de la plataforma no está listo.' : 'El WhatsApp de la plataforma no está encendido.'} Se conecta desde Configuración.</p>}
              </section>
              {email ? (
                <MessageFields idPrefix="platform-campaign" required={false} previewable={false} subject={draft.subject} onSubject={(subject) => change({ subject })} body={draft.body} onBody={(body) => change({ body })} variables={variables} subjectPlaceholder="Ej. [Nombre], tu prueba termina pronto" minHeight={180} hint="Cada dato se cambia por el de cada persona. Al final se agrega solo un enlace para dejar de recibir promociones." />
              ) : (
                <WhatsAppTemplateFields idPrefix="platform-campaign" template={draft.template} onTemplate={(template) => change({ template })} language={draft.language} onLanguage={(language) => change({ language })} params={draft.params} onParams={(params) => change({ params })} variables={variables} maxParams={options.limits.params} approved={templates} optOut={false} hint="WhatsApp solo deja empezar una conversación con una plantilla aprobada por Meta." />
              )}
              <section className="space-y-4 rounded-2xl border border-slate-200 p-4" data-ab-test>
                <div className="flex items-start justify-between gap-3">
                  <div>
                    <SectionTitle>Probar dos versiones</SectionTitle>
                    <p className="mt-1 text-xs text-slate-600">{(audience?.eligible ?? 0) >= options.limits.ab_full ? `Un ${options.limits.ab_share} % recibe la versión A y otro ${options.limits.ab_share} % la B. A las ${options.limits.ab_hours} horas, el resto recibe la que funcionó mejor.` : `La mitad recibe la versión A y la otra mitad la B. Desde ${options.limits.ab_full} personas se prueba primero con una parte.`}</p>
                  </div>
                  <Switch checked={draft.testing} onChange={(testing) => change({ testing })} label="Probar dos versiones" />
                </div>
                {draft.testing && (email
                  ? <MessageFields idPrefix="platform-campaign-b" required={false} previewable={false} subject={draft.subjectB} onSubject={(subjectB) => change({ subjectB })} body={draft.bodyB} onBody={(bodyB) => change({ bodyB })} variables={variables} minHeight={120} hint="Escribe solo lo que cambia. Lo que dejes vacío sale igual que en la A." />
                  : <WhatsAppTemplateFields idPrefix="platform-campaign-b" template={draft.templateB} onTemplate={(templateB) => change({ templateB })} language={draft.languageB} onLanguage={(languageB) => change({ languageB })} params={draft.paramsB} onParams={(paramsB) => change({ paramsB })} variables={variables} maxParams={options.limits.params} approved={templates} optOut={false} hint="La otra plantilla que quieres probar." />)}
              </section>
            </div>
            <aside className="space-y-2 lg:col-span-2" data-campaign-preview>
              <span className="block text-xs font-semibold text-slate-600">{audience?.sample ? `Así le llega a ${audience.sample.name}` : 'Así le llega'}</span>
              <div className="space-y-2 rounded-2xl border border-slate-200 p-4">
                {email ? <><p className="break-words text-sm font-bold text-slate-900">{sample(draft.subject) || 'Sin asunto'}</p><RichTextView body={sample(draft.body)} className="break-words text-sm text-slate-700" /></> : <p className="whitespace-pre-line text-sm text-slate-700">{templateText(draft.template, draft.language) || 'Elige una plantilla de la lista para ver su texto.'}</p>}
              </div>
            </aside>
          </div>
        )}

        {step === 3 && (
          <div className="max-w-xl space-y-5">
            <div role="radiogroup" aria-label="Cuándo sale" className="grid grid-cols-2 gap-3">
              {([['now', 'Ahora'], ['later', 'Otro día u hora']] as const).map(([key, label]) => <OptionCard key={key} type="button" role="radio" aria-checked={draft.when === key} selected={draft.when === key} data-when={key} onClick={() => change({ when: key })} className="rounded-xl border px-4 py-3 text-left text-sm font-bold text-slate-700">{label}</OptionCard>)}
            </div>
            {!now && (
              <div className="grid grid-cols-2 gap-3" data-schedule-fields>
                <div><span className={labelClass}>Día</span><DateField ariaLabel="Día del envío" value={draft.date} min={todayISO()} onChange={(date) => change({ date })} /></div>
                <div><span className={labelClass}>Hora</span><TimeField ariaLabel="Hora del envío" value={draft.time} onChange={(time) => change({ time })} /></div>
              </div>
            )}
            <p className="text-xs text-slate-600">Las campañas salen de {options.hours.from}:00 a {options.hours.until}:00. Si la envías ahora y ya pasó esa hora, los mensajes esperan hasta las {options.hours.from}:00.</p>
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
              {audience && <p className="rounded-2xl border border-slate-200 p-4 text-sm text-slate-700" data-cost>Costo aproximado: <strong className="font-bold text-brand-ink">{costLine(audience)}</strong>. Lo paga la plataforma{email ? '' : ' a Meta'}.</p>}
              {channelOff && <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">Antes de enviarla, conecta el {email ? 'correo' : 'WhatsApp'} de la plataforma en Configuración.</p>}
              {!scheduled && (
                <section className="space-y-2" data-send-test>
                  <SectionTitle>Mírala primero en tu {email ? 'correo' : 'celular'}</SectionTitle>
                  <div className="flex flex-wrap gap-2">
                    {(draft.testing ? (['a', 'b'] as const) : (['a'] as const)).map((variant) => <Button key={variant} type="button" variant="secondary" disabled={saving || Boolean(problems[2])} onClick={() => test(variant)} className="inline-flex items-center gap-2 disabled:opacity-50"><FlaskConical size={16} /> {draft.testing ? `Enviarme la versión ${variant.toUpperCase()}` : 'Enviarme una prueba'}</Button>)}
                  </div>
                </section>
              )}
            </div>
            <Count audience={audience} counting={counting} />
          </div>
        )}

        <ErrorAlert message={error} />
        <SuccessAlert message={notice} />

        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-4">
          <Button type="button" variant="secondary" disabled={step === 0 || saving} onClick={() => goTo(step - 1)} className="inline-flex items-center gap-2 disabled:opacity-50"><ArrowLeft size={16} /> Atrás</Button>
          <div className="flex flex-wrap items-center gap-3">
            {!scheduled && <Button type="button" variant="secondary" data-save-draft disabled={saving || !draft.name.trim()} onClick={() => saveDraft()} className="disabled:opacity-50">Guardar borrador</Button>}
            {step < LAST ? (
              <Button type="button" variant="primary" data-next disabled={saving} onClick={() => saveDraft(() => goTo(step + 1))} className="inline-flex items-center gap-2">{saving ? 'Guardando...' : 'Siguiente'} <ArrowRight size={16} /></Button>
            ) : (
              <button type="button" data-submit disabled={saving || !canSend} onClick={send} className="inline-flex items-center gap-2 rounded-xl bg-cta px-5 py-2.5 text-sm font-bold text-cta-on shadow-sm transition-colors hover:bg-cta-hover disabled:opacity-50">
                <Send size={16} /> {saving ? 'Un momento...' : !now ? (scheduled ? 'Guardar cambios' : 'Programar') : Number(audience?.cost.total ?? 0) > 0 ? `Enviar por ${unitMoney(audience!.cost.total, audience!.cost.currency)}` : `Enviar a ${audience?.eligible ?? 0}`}
              </button>
            )}
          </div>
        </div>
      </section>
    </div>
  );
}
