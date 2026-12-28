'use client';

import { useEffect, useRef, useState } from 'react';
import { useParams, useRouter } from 'next/navigation';
import { ArrowDown, ArrowUp, Clock, Filter, FlaskConical, ListChecks, Mail, OctagonX, Pencil, Play, Plus, SkipForward, Tag, Trash2, Workflow, type LucideIcon } from 'lucide-react';
import { ErrorAlert, LoadError, SuccessAlert } from '@/app/components/common/Alert';
import BackLink from '@/app/components/common/BackLink';
import Badge from '@/app/components/common/Badge';
import Button from '@/app/components/common/Button';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import SectionTitle from '@/app/components/common/SectionTitle';
import Select from '@/app/components/common/Select';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import StepDrawer from '@/features/automations/components/StepDrawer';
import { describeStep, move, newStep, stepReady, type FlowStep, type StepType } from '@/features/automations/flows';
import { unitMoney } from '@/features/wallet/wallet';
import { useLoad } from '@/hooks/useLoad';
import { api } from '@/lib/axios';
import { AUTOMATIONS, CONSOLE_WORDS, firstStop, flowOptionsFor, people, type AutomationEstimate, type PlatformAutomation, type PlatformAutomationOptions } from '../growth';
import SendingNotice from './SendingNotice';

const ICONS: Record<StepType, LucideIcon> = { wait: Clock, send: Mail, stop_if: OctagonX, only_if: Filter, task: ListChecks, tag: Tag, next: SkipForward };
const iconButton = 'p-2 text-slate-500 rounded-lg transition-colors hover:text-brand-ink hover:bg-slate-100 disabled:opacity-40';

interface Draft { name: string; trigger: string; steps: FlowStep[] }

const draftOf = (item: PlatformAutomation): Draft => ({ name: item.name, trigger: item.trigger_event, steps: item.steps ?? [] });

export default function PlatformAutomationEditor() {
  const { id } = useParams<{ id: string }>();
  const router = useRouter();
  const [draft, setDraft] = useState<Draft | null>(null);
  const [estimate, setEstimate] = useState<AutomationEstimate | null>(null);
  const [editing, setEditing] = useState<{ index: number; step: FlowStep; isNew: boolean } | null>(null);
  const [starting, setStarting] = useState<string | null>(null);
  const [testing, setTesting] = useState<string | null>(null);
  const [asking, setAsking] = useState<'' | 'off' | 'delete'>('');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [spoken, setSpoken] = useState('');
  const list = useRef<HTMLOListElement>(null);
  const { data, setData, error: loadError, reload } = useLoad(
    () => Promise.all([api.get<PlatformAutomation>(`/admin/platform-automations/${id}`), api.get<PlatformAutomationOptions>('/admin/platform-automations/options')]).then(([item, options]) => {
      setDraft((current) => current ?? draftOf(item.data));
      return { item: item.data, options: options.data };
    }),
    [id],
    (err) => apiError(err, 'No se pudo abrir la automatización.'),
  );

  const body = draft ? JSON.stringify({ trigger_event: draft.trigger, steps: draft.steps }) : '';
  useEffect(() => {
    if (!body) return;
    let current = true;
    const timer = setTimeout(() => {
      api.post<AutomationEstimate>('/admin/platform-automations/estimate', JSON.parse(body)).then((res) => current && setEstimate(res.data)).catch(() => current && setEstimate(null));
    }, 500);
    return () => { current = false; clearTimeout(timer); };
  }, [body]);

  if (!data || !draft) {
    return loadError ? <div className="space-y-4"><BackLink href={AUTOMATIONS}>Automatizaciones</BackLink><LoadError message={loadError} onRetry={reload} /></div> : <p className="py-10 text-center text-sm text-slate-500" role="status">Abriendo la automatización…</p>;
  }

  const { item, options: raw } = data;
  const { options, trigger } = flowOptionsFor(raw, draft.trigger);
  const dirty = JSON.stringify(draftOf(item)) !== JSON.stringify(draft);
  const problems = draft.steps.map((step) => stepReady(step, options, CONSOLE_WORDS) || (step.type === 'stop_if' && !options.stops.some((stop) => stop.key === step.what) ? 'Elige qué la detiene: el inicio cambió.' : ''));
  const canStart = draft.steps.some((s) => s.type === 'send' || s.type === 'task') && problems.every((p) => !p);
  const sends = draft.steps.map((step, index) => ({ step, index })).filter(({ step }) => step.type === 'send');
  const setSteps = (steps: FlowStep[]) => { setNotice(''); setDraft({ ...draft, steps }); };

  const save = async (active: boolean) => {
    try {
      setSaving(true);
      setError('');
      setNotice('');
      const res = await api.put<PlatformAutomation>(`/admin/platform-automations/${id}`, { ...(dirty ? { name: draft.name.trim(), trigger_event: draft.trigger, steps: draft.steps } : {}), active });
      setData({ item: res.data, options: raw });
      setDraft(draftOf(res.data));
      setNotice(active !== item.active ? (active ? 'Automatización encendida.' : 'Automatización apagada.') : 'Automatización guardada.');
      setAsking('');
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar la automatización.'));
    } finally {
      setSaving(false);
    }
  };

  const remove = async () => {
    try {
      setSaving(true);
      await api.delete(`/admin/platform-automations/${id}`);
      router.push(AUTOMATIONS);
    } catch (err) {
      setError(apiError(err, 'No se pudo borrar la automatización.'));
      setSaving(false);
    }
  };

  const test = async (event: React.FormEvent) => {
    event.preventDefault();
    try {
      setSaving(true);
      setError('');
      const { data: sent } = await api.post<{ message: string }>(`/admin/platform-automations/${id}/test`, { step: draft.steps[Number(testing)] });
      setTesting(null);
      setNotice(sent.message);
    } catch (err) {
      setError(apiError(err, 'No se pudo enviar la prueba.'));
    } finally {
      setSaving(false);
    }
  };

  const shift = (index: number, to: number) => {
    setSteps(move(draft.steps, index, to));
    setSpoken(`El paso ${index + 1} ahora es el paso ${to + 1}.`);
    requestAnimationFrame(() => list.current?.querySelector<HTMLElement>(`[data-step="${to + 1}"] [data-edit-step]`)?.focus());
  };

  const results: [string, string][] = [
    ['Entraron', String(item.month.entered)],
    ['Dieron resultado', String(item.month.good)],
    ['Mensajes enviados', String(item.month.sent)],
    ['Los leyeron', String(item.month.read)],
    ...(item.month.failed > 0 ? [['Con error', String(item.month.failed)] as [string, string]] : []),
    ...(item.month.skipped > 0 ? [['No se enviaron', String(item.month.skipped)] as [string, string]] : []),
    ['Costó', unitMoney(item.month.cost, item.estimate.currency)],
  ];

  return (
    <div className="mb-8 space-y-6" data-platform-editor>
      <BackLink href={AUTOMATIONS}>Automatizaciones</BackLink>

      <div className="flex flex-wrap items-end justify-between gap-4">
        <div className="min-w-0 flex-1 space-y-2 sm:min-w-80">
          <label className={labelClass} htmlFor="platform-automation-name">Nombre</label>
          <input id="platform-automation-name" maxLength={150} className={`${inputClass} max-w-xl font-bold`} value={draft.name} onChange={(e) => setDraft({ ...draft, name: e.target.value })} />
          <div className="flex flex-wrap items-center gap-2 text-xs text-slate-600">
            <Badge tone={item.active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'} nowrap>{item.active ? 'Encendida' : 'Apagada'}</Badge>
            {item.inside > 0 && <span>{people(item.inside)} adentro</span>}
            {dirty && <span className="font-semibold text-amber-800" data-unsaved>Tienes cambios sin guardar</span>}
          </div>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <Button type="button" variant="secondary" data-test disabled={saving || draft.trigger !== item.trigger_event || sends.length === 0} title={draft.trigger !== item.trigger_event ? 'Guarda antes de probar' : undefined} onClick={() => { setError(''); setTesting(String(sends[0]?.index ?? 0)); }} className="inline-flex items-center gap-2 disabled:opacity-50"><FlaskConical size={16} /> Probar conmigo</Button>
          <Button type="button" variant="secondary" data-toggle disabled={saving || (!item.active && !canStart)} onClick={() => (item.active ? setAsking('off') : save(true))} className="disabled:opacity-50">{item.active ? 'Apagar' : dirty ? 'Guardar y encender' : 'Encender'}</Button>
          <Button type="button" variant="primary" data-save disabled={saving || !dirty || !draft.name.trim()} onClick={() => save(item.active)}>{saving ? 'Guardando...' : 'Guardar'}</Button>
        </div>
      </div>

      <SendingNotice sending={raw.sending} onChanged={reload} />
      <ErrorAlert message={testing === null ? error : ''} />
      <SuccessAlert message={notice} />
      <p className="sr-only" role="status">{spoken}</p>

      {asking && (
        <div role="alertdialog" aria-label={asking === 'off' ? 'Apagar la automatización' : 'Borrar la automatización'} className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3" data-asking={asking}>
          <p className="text-sm text-amber-900">{asking === 'off' ? '¿Apagar esta automatización?' : '¿Borrar esta automatización? No se puede recuperar.'} {item.inside > 0 ? `Hay ${people(item.inside)} adentro que ya no recibirán los pasos que faltan.` : 'No hay nadie adentro.'}</p>
          <div className="flex gap-2">
            <Button type="button" variant="secondary" onClick={() => setAsking('')}>Volver</Button>
            <Button type="button" variant="primary" autoFocus disabled={saving} data-confirm onClick={() => (asking === 'off' ? save(false) : remove())}>{asking === 'off' ? 'Sí, apagar' : 'Sí, borrar'}</Button>
          </div>
        </div>
      )}

      <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div className="space-y-4 lg:col-span-2">
          <section className="flex items-start justify-between gap-3 rounded-2xl border border-slate-200 bg-white p-4" data-start>
            <div className="flex items-start gap-3">
              <span className="rounded-xl bg-brand-tint p-2 text-brand-ink"><Play size={18} aria-hidden="true" /></span>
              <div>
                <span className="block text-xs font-semibold text-slate-500">Empieza</span>
                <span className="block text-sm font-bold text-slate-800">{trigger?.label ?? item.trigger_label}</span>
                {estimate && <span className="mt-1 block text-xs text-slate-600">Cerca de {people(estimate.people)} al mes</span>}
              </div>
            </div>
            <button type="button" className="text-xs font-bold text-brand-accent hover:text-brand-ink" data-change-trigger onClick={() => setStarting(draft.trigger)}>Cambiar</button>
          </section>

          <ol ref={list} className="space-y-3" aria-label="Pasos">
            {draft.steps.map((step, index) => {
              const Icon = ICONS[step.type];
              const text = describeStep(step, options, CONSOLE_WORDS);
              const passed = dirty ? undefined : item.passed?.[index];
              return (
                <li key={step.id ?? `new-${index}`} data-step={index + 1} className={`flex flex-wrap items-start justify-between gap-3 rounded-2xl border bg-white p-4 ${problems[index] ? 'border-amber-300' : 'border-slate-200'}`}>
                  <div className="flex min-w-0 flex-1 basis-full items-start gap-3 sm:basis-0">
                    <span className="rounded-xl bg-slate-100 p-2 text-slate-600"><Icon size={18} aria-hidden="true" /></span>
                    <div className="min-w-0">
                      <span className="block text-xs font-semibold text-slate-500">Paso {index + 1}</span>
                      <span className="block text-sm font-bold text-slate-800">{text.title}</span>
                      {text.detail && <span className="block break-words text-xs text-slate-600">{text.detail}</span>}
                      {passed && passed.reached > 0 && <span className="mt-1 block text-xs font-semibold text-brand-ink">{passed.reached} llegaron aquí{passed.waiting > 0 ? ` · ${passed.waiting} esperando` : ''}</span>}
                      {problems[index] && <span className="mt-1 block text-xs font-semibold text-amber-800">{problems[index]}</span>}
                    </div>
                  </div>
                  <div className="ml-auto flex items-center">
                    <button type="button" className={iconButton} aria-label={`Subir el paso ${index + 1}`} title="Subir" disabled={index === 0} onClick={() => shift(index, index - 1)}><ArrowUp size={16} /></button>
                    <button type="button" className={iconButton} aria-label={`Bajar el paso ${index + 1}`} title="Bajar" disabled={index === draft.steps.length - 1} onClick={() => shift(index, index + 1)}><ArrowDown size={16} /></button>
                    <button type="button" className={iconButton} aria-label={`Editar el paso ${index + 1}`} title="Editar" data-edit-step onClick={() => setEditing({ index, step, isNew: false })}><Pencil size={16} /></button>
                    <button type="button" className={`${iconButton} hover:text-rose-600`} aria-label={`Quitar el paso ${index + 1}`} title="Quitar" onClick={() => { setSteps(draft.steps.filter((_, i) => i !== index)); setSpoken(`Quitaste el paso ${index + 1}.`); }}><Trash2 size={16} /></button>
                  </div>
                </li>
              );
            })}
          </ol>
          {draft.steps.length === 0 && <p className="rounded-2xl border border-dashed border-slate-300 p-6 text-center text-sm text-slate-600">Agrega el primer paso. Para encenderla necesita al menos un mensaje o una tarea.</p>}

          <section className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4" data-add-step>
            <SectionTitle>Agregar un paso</SectionTitle>
            {draft.steps.length >= options.max_steps ? <p className="text-xs text-slate-600">Ya tiene {options.max_steps} pasos, que es el máximo.</p> : (
              <div className="flex flex-wrap gap-2">
                {options.step_types.map((type) => (
                  <button key={type.key} type="button" data-add={type.key} onClick={() => setEditing({ index: draft.steps.length, step: firstStop(options, newStep(type.key as StepType, trigger, options)), isNew: true })} className="inline-flex items-center gap-1.5 rounded-xl border border-brand-soft bg-brand-soft/15 px-3 py-2 text-xs font-semibold text-brand-ink transition-colors hover:bg-brand-soft/30"><Plus size={14} /> {type.label}</button>
                ))}
              </div>
            )}
          </section>
        </div>

        <aside className="space-y-4">
          <section className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4" data-results>
            <SectionTitle>Últimos 30 días</SectionTitle>
            <dl className="space-y-2">{results.map(([label, value]) => <div key={label} className="flex items-baseline justify-between gap-3 text-sm"><dt className="text-slate-600">{label}</dt><dd className="font-bold text-slate-800">{value}</dd></div>)}</dl>
            {(item.stopped?.length ?? 0) > 0 && (
              <div>
                <span className="block text-xs font-bold text-slate-700">Por qué salieron</span>
                <ul className="mt-1 space-y-1">{item.stopped!.map((s) => <li key={s.reason} className="flex justify-between gap-3 text-xs text-slate-600"><span>{s.label}</span><span className="font-semibold">{s.total}</span></li>)}</ul>
              </div>
            )}
          </section>
          <section className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4" data-estimate>
            <SectionTitle>Costo aproximado del mes</SectionTitle>
            <dl className="space-y-2 text-sm">
              <div className="flex justify-between gap-3"><dt className="text-slate-600">WhatsApp (Meta)</dt><dd className="font-bold text-slate-800">{estimate ? unitMoney(estimate.whatsapp, estimate.currency) : '—'}</dd></div>
              <div className="flex justify-between gap-3"><dt className="text-slate-600">Correos</dt><dd className="font-bold text-slate-800">{estimate ? unitMoney(estimate.email, estimate.currency) : '—'}</dd></div>
            </dl>
            <p className="text-xs text-slate-600">Lo paga la plataforma.</p>
          </section>
          <section className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4" data-rules>
            <SectionTitle>Reglas</SectionTitle>
            <ul className="list-disc space-y-1.5 pl-4 text-xs text-slate-600">
              <li>Las promociones salen de {options.hours.from}:00 a {options.hours.until}:00, solo a quienes las aceptaron y como máximo una por semana.</li>
              <li>Mientras esté encendida, reemplaza al correo o WhatsApp de siempre por el mismo motivo: nadie recibe los dos.</li>
              <li>El aviso dentro del sistema sigue saliendo.</li>
            </ul>
          </section>
          <button type="button" data-delete onClick={() => setAsking('delete')} className="inline-flex items-center gap-1.5 px-1 text-xs font-bold text-rose-700 hover:underline"><Trash2 size={14} /> Borrar esta automatización</button>
        </aside>
      </div>

      {editing && (
        <StepDrawer key={`${editing.index}-${editing.step.type}`} step={editing.step} title={options.step_types.find((t) => t.key === editing.step.type)?.label ?? 'Paso'} options={options} trigger={trigger} about={trigger?.about ?? null} triggerKey={draft.trigger} words={CONSOLE_WORDS}
          onClose={() => setEditing(null)}
          onSave={(step) => { setSteps(editing.isNew ? [...draft.steps, step] : draft.steps.map((s, i) => (i === editing.index ? step : s))); setSpoken(editing.isNew ? `Agregaste el paso ${editing.index + 1}.` : `Cambiaste el paso ${editing.index + 1}.`); setEditing(null); }} />
      )}

      <FormDrawer isOpen={starting !== null} onClose={() => setStarting(null)} title="Cuándo empieza" subtitle="Elige qué tiene que pasar" icon={<Workflow size={18} />}>
        {starting !== null && (
          <form className="space-y-5" onSubmit={(event) => { event.preventDefault(); setDraft({ ...draft, trigger: starting }); setStarting(null); }}>
            <Select label="Empieza" clearable={false} value={starting} options={raw.triggers.map((t) => ({ value: t.key, label: t.label }))} onChange={(e) => setStarting(String(e.target.value))} />
            <DrawerFooter look="modern" onCancel={() => setStarting(null)} submitLabel="Listo" submitData={{ 'data-save-trigger': true }} />
          </form>
        )}
      </FormDrawer>

      <FormDrawer isOpen={testing !== null} onClose={() => setTesting(null)} title="Probar conmigo" subtitle="Te llega a ti, a nadie más" icon={<FlaskConical size={18} />}>
        {testing !== null && (
          <form className="space-y-5" onSubmit={test}>
            <Select label="Qué mensaje" clearable={false} value={testing} options={sends.map(({ step, index }) => ({ value: String(index), label: `Paso ${index + 1}: ${step.subject || step.template?.name || 'mensaje'}` }))} onChange={(e) => setTesting(String(e.target.value))} />
            <ErrorAlert message={error} />
            <DrawerFooter look="modern" onCancel={() => setTesting(null)} saving={saving} savingLabel="Enviando..." submitLabel="Enviarme la prueba" submitData={{ 'data-send-test': true }} />
          </form>
        )}
      </FormDrawer>
    </div>
  );
}
