'use client';

import { useEffect, useRef, useState } from 'react';
import { useRouter } from 'next/navigation';
import { ArrowDown, ArrowUp, Clock, Filter, FlaskConical, ListChecks, Mail, OctagonX, Pencil, Play, Plus, SkipForward, Tag, Trash2, Workflow, type LucideIcon } from 'lucide-react';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import BackLink from '@/app/components/common/BackLink';
import Badge from '@/app/components/common/Badge';
import Button from '@/app/components/common/Button';
import Can, { useCan } from '@/app/components/common/Can';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import SectionTitle from '@/app/components/common/SectionTitle';
import Select from '@/app/components/common/Select';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import { money } from '@/features/sales/sales';
import { unitMoney } from '@/features/wallet/wallet';
import { useLoad } from '@/hooks/useLoad';
import { api } from '@/lib/axios';
import StepDrawer from './StepDrawer';
import TriggerFields from './TriggerFields';
import { costText, describeStep, move, newStep, repeatOptions, stepReady, stepTypesFor, type Flow, type FlowConfig, type FlowEstimate, type FlowOptions, type FlowStats, type FlowStep, type StepType } from '../flows';

const ICONS: Record<StepType, LucideIcon> = { wait: Clock, send: Mail, stop_if: OctagonX, only_if: Filter, task: ListChecks, tag: Tag, next: SkipForward };

interface Draft {
  name: string;
  trigger: string;
  config: FlowConfig;
  steps: FlowStep[];
  repeat: number;
  condition: string;
}

const draftOf = (flow: Flow): Draft => ({ name: flow.name, trigger: flow.trigger_event, config: flow.conditions, steps: flow.steps, repeat: flow.repeat_days, condition: flow.condition === null ? '' : String(flow.condition) });
const iconButton = 'p-2 text-slate-500 rounded-lg transition-colors hover:text-brand-ink hover:bg-slate-100 disabled:opacity-40';

export default function FlowEditor({ id }: { id: string }) {
  const router = useRouter();
  const { allowed: canEdit } = useCan('automations.edit');
  const [draft, setDraft] = useState<Draft | null>(null);
  const { data, setData, error, setError, loading, reload } = useLoad(
    () => Promise.all([api.get<Flow>(`/automations/${id}`), api.get<FlowOptions>('/automations/options')]).then(([flow, options]) => {
      setDraft(draftOf(flow.data));
      return { flow: flow.data, options: options.data };
    }),
    [id],
    (err) => apiError(err, 'No se pudo abrir la automatización.'),
  );
  const { data: stats, reload: reloadStats } = useLoad<FlowStats>(() => api.get<FlowStats>(`/automations/${id}/stats`).then((res) => res.data), [id], () => '');
  const [estimate, setEstimate] = useState<FlowEstimate | null>(null);
  const [editing, setEditing] = useState<{ index: number; step: FlowStep; isNew: boolean } | null>(null);
  const [starting, setStarting] = useState<{ trigger: string; config: FlowConfig } | null>(null);
  const [testing, setTesting] = useState(false);
  const [asking, setAsking] = useState<'off' | 'delete' | null>(null);
  const [saving, setSaving] = useState(false);
  const [notice, setNotice] = useState('');
  const [spoken, setSpoken] = useState('');
  const listRef = useRef<HTMLOListElement>(null);

  const flow = data?.flow ?? null;
  const options = data?.options ?? null;

  const body = draft ? JSON.stringify({ id, trigger_event: draft.trigger, conditions: draft.config, repeat_days: draft.repeat, steps: draft.steps, ...(draft.condition ? { condition: Number(draft.condition) } : {}) }) : '';

  useEffect(() => {
    if (!body) return;
    let current = true;
    const timer = setTimeout(() => {
      api.post<FlowEstimate>('/automations/estimate', JSON.parse(body)).then((res) => current && setEstimate(res.data)).catch(() => current && setEstimate(null));
    }, 500);
    return () => { current = false; clearTimeout(timer); };
  }, [body]);

  if (!flow || !options || !draft) {
    return loading ? <p className="py-10 text-center text-sm text-slate-500" role="status">Abriendo la automatización…</p> : (
      <div className="space-y-4">
        <BackLink href="/automations">Automatizaciones</BackLink>
        <ErrorAlert message={error || 'No se pudo abrir la automatización.'} />
        <Button type="button" variant="secondary" onClick={() => reload()}>Reintentar</Button>
      </div>
    );
  }

  const trigger = options.triggers.find((t) => t.key === draft.trigger);
  const about = trigger ? trigger.about : flow.about;
  const dirty = JSON.stringify(draftOf(flow)) !== JSON.stringify(draft);
  const problems = draft.steps.map((step) => stepReady(step, options));
  const canStart = draft.steps.some((s) => s.type === 'send' || s.type === 'task') && problems.every((p) => !p);
  const full = draft.steps.length >= options.max_steps;
  const setSteps = (steps: FlowStep[]) => { setNotice(''); setDraft({ ...draft, steps }); };

  const save = async (active: boolean, steps = draft.steps) => {
    try {
      setSaving(true);
      setError('');
      setNotice('');
      const res = await api.put<Flow>(`/automations/${id}/steps`, {
        ...(flow.custom ? { name: draft.name, trigger_event: draft.trigger, conditions: draft.config } : draft.condition ? { condition: Number(draft.condition) } : {}),
        steps,
        repeat_days: draft.repeat,
        active,
      });
      setData({ flow: res.data, options });
      setDraft(draftOf(res.data));
      setNotice(res.data.message ?? 'Automatización guardada.');
      setAsking(null);
      reloadStats();
      return true;
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar la automatización.'));
      return false;
    } finally {
      setSaving(false);
    }
  };

  const remove = async () => {
    try {
      setSaving(true);
      await api.delete(`/automations/${id}`);
      router.push('/automations');
    } catch (err) {
      setError(apiError(err, 'No se pudo borrar la automatización.'));
      setSaving(false);
    }
  };

  const shift = (index: number, to: number) => {
    setSteps(move(draft.steps, index, to));
    setSpoken(`El paso ${index + 1} ahora es el paso ${to + 1}.`);
    requestAnimationFrame(() => listRef.current?.querySelector<HTMLElement>(`[data-step="${to + 1}"] [data-edit-step]`)?.focus());
  };

  const results: [string, string][] = stats ? [
    ['Entraron', String(stats.entered)],
    ['Leyeron', String(stats.read)],
    ['Reservaron', String(stats.booked)],
    ['Ventas de quienes recibieron el mensaje', money(stats.sales)],
    ['Costo', costText(stats.cost) || 'Sin costo'],
  ] : [];

  return (
    <div className="mb-8 space-y-6" data-flow-editor>
      <BackLink href="/automations">Automatizaciones</BackLink>

      <div className="flex flex-wrap items-end justify-between gap-4">
        <div className="min-w-0 flex-1 space-y-2 sm:min-w-80">
          {flow.custom && canEdit ? (
            <>
              <label className={labelClass} htmlFor="flow-name">Nombre</label>
              <input id="flow-name" maxLength={120} className={`${inputClass} max-w-xl font-bold`} value={draft.name} onChange={(e) => setDraft({ ...draft, name: e.target.value })} />
            </>
          ) : <h1 className="text-xl font-extrabold text-brand-ink">{flow.name}</h1>}
          <div className="flex flex-wrap items-center gap-2 text-xs text-slate-600">
            <Badge tone={flow.active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'} nowrap>{flow.active ? 'Encendida' : 'Apagada'}</Badge>
            {flow.inside > 0 && <span>{flow.inside === 1 ? '1 persona adentro' : `${flow.inside} personas adentro`}</span>}
            {dirty && <span className="font-semibold text-amber-800" data-unsaved>Tienes cambios sin guardar</span>}
          </div>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <Can permission="automations.edit" what="probar automatizaciones">
            <Button type="button" variant="secondary" disabled={saving || !canStart} onClick={() => setTesting(true)} className="inline-flex items-center gap-2 disabled:opacity-50"><FlaskConical size={16} /> Probar conmigo</Button>
          </Can>
          <Can permission="automations.edit" what="cambiar automatizaciones">
            <Button type="button" variant="secondary" disabled={saving || (!flow.active && !canStart)} data-toggle-flow onClick={() => (flow.active ? setAsking('off') : save(true))} className="disabled:opacity-50">{flow.active ? 'Apagar' : dirty ? 'Guardar y encender' : 'Encender'}</Button>
          </Can>
          <Can permission="automations.edit" what="cambiar automatizaciones">
            <Button type="button" variant="primary" disabled={saving || !dirty} data-save-flow onClick={() => save(flow.active)}>{saving ? 'Guardando...' : 'Guardar'}</Button>
          </Can>
        </div>
      </div>

      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />
      <p className="sr-only" role="status">{spoken}</p>

      {asking && (
        <div role="alertdialog" aria-label={asking === 'off' ? 'Apagar la automatización' : 'Borrar la automatización'} className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3" data-asking={asking}>
          <p className="text-sm text-amber-900">
            {asking === 'off' ? '¿Apagar esta automatización?' : '¿Borrar esta automatización? No se puede recuperar.'}{' '}
            {flow.inside > 0 ? `Hay ${flow.inside === 1 ? '1 persona adentro: ya no recibirá' : `${flow.inside} personas adentro: ya no recibirán`} los pasos que faltan.` : 'No hay nadie adentro.'}
          </p>
          <div className="flex gap-2">
            <Button type="button" variant="secondary" onClick={() => setAsking(null)}>Volver</Button>
            <Button type="button" variant="primary" disabled={saving} data-confirm-asking autoFocus onClick={() => (asking === 'off' ? save(false) : remove())}>{asking === 'off' ? 'Sí, apagar' : 'Sí, borrar'}</Button>
          </div>
        </div>
      )}

      <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div className="space-y-4 lg:col-span-2">
          <section className="flex items-start justify-between gap-3 rounded-2xl border border-slate-200 bg-white p-4" data-flow-start>
            <div className="flex items-start gap-3">
              <span className="rounded-xl bg-brand-tint p-2 text-brand-ink"><Play size={18} /></span>
              <div>
                <span className="block text-xs font-semibold text-slate-500">Empieza cuando</span>
                <span className="block text-sm font-bold text-slate-800">{trigger?.label ?? flow.trigger_label}</span>
                <span className="block text-xs text-slate-600">{draft.trigger === flow.trigger_event && JSON.stringify(draft.config) === JSON.stringify(flow.conditions) ? flow.when : trigger?.when}</span>
                {estimate && <span className="mt-1 block text-xs text-slate-500">{estimate.approximate ? 'Cerca de ' : ''}{estimate.people === 1 ? '1 persona al mes' : `${estimate.people} personas al mes`}</span>}
                {flow.condition !== null && (
                  <label className="mt-2 flex items-center gap-2 text-xs font-semibold text-slate-600">
                    {flow.trigger_event === 'package_low' ? 'Cuando le queden estas sesiones' : 'Con estos días de anticipación'}
                    <input inputMode="numeric" disabled={!canEdit} className={`${inputClass} w-20`} value={draft.condition} onChange={(e) => setDraft({ ...draft, condition: e.target.value.replace(/\D/g, '').slice(0, 2) })} />
                  </label>
                )}
              </div>
            </div>
            {flow.custom && canEdit && <button type="button" className="text-xs font-bold text-brand-accent hover:text-brand-ink" data-change-trigger onClick={() => setStarting({ trigger: draft.trigger, config: draft.config })}>Cambiar</button>}
          </section>

          <ol ref={listRef} className="space-y-3" aria-label="Pasos">
            {draft.steps.map((step, index) => {
              const Icon = ICONS[step.type];
              const text = describeStep(step, options);
              const cost = estimate?.steps[index];
              const passed = !dirty ? stats?.steps[index] : undefined;
              return (
                <li key={step.id ?? `new-${index}`} data-step={index + 1} className={`flex flex-wrap items-start justify-between gap-3 rounded-2xl border bg-white p-4 ${problems[index] ? 'border-amber-300' : 'border-slate-200'}`}>
                  <div className="flex min-w-0 flex-1 basis-full items-start gap-3 sm:basis-0">
                    <span className="rounded-xl bg-slate-100 p-2 text-slate-600"><Icon size={18} aria-hidden="true" /></span>
                    <div className="min-w-0">
                      <span className="block text-xs font-semibold text-slate-500">Paso {index + 1}</span>
                      <span className="block text-sm font-bold text-slate-800">{text.title}</span>
                      {text.detail && <span className="block break-words text-xs text-slate-600">{text.detail}</span>}
                      {step.type === 'send' && cost && (
                        <span className="mt-1 block text-xs text-slate-500" data-step-cost>
                          Hasta {cost.people} al mes{cost.unit ? ` · ${unitMoney(cost.unit, 'PEN')} cada uno${cost.channel === 'whatsapp' ? ', aproximado; lo cobra Meta' : ', de tu saldo'}` : ''}
                        </span>
                      )}
                      {passed && passed.reached > 0 && <span className="mt-1 block text-xs font-semibold text-brand-ink">{passed.reached} llegaron aquí{passed.waiting > 0 ? ` · ${passed.waiting} esperando` : ''}</span>}
                      {problems[index] && <span className="mt-1 block text-xs font-semibold text-amber-800">{problems[index]}</span>}
                    </div>
                  </div>
                  {canEdit && (
                    <div className="ml-auto flex items-center">
                      <button type="button" className={iconButton} aria-label={`Subir el paso ${index + 1}`} title="Subir" disabled={index === 0} onClick={() => shift(index, index - 1)}><ArrowUp size={16} /></button>
                      <button type="button" className={iconButton} aria-label={`Bajar el paso ${index + 1}`} title="Bajar" disabled={index === draft.steps.length - 1} onClick={() => shift(index, index + 1)}><ArrowDown size={16} /></button>
                      <button type="button" className={iconButton} aria-label={`Editar el paso ${index + 1}`} title="Editar" data-edit-step onClick={() => setEditing({ index, step, isNew: false })}><Pencil size={16} /></button>
                      <button type="button" className={`${iconButton} hover:text-rose-600`} aria-label={`Quitar el paso ${index + 1}`} title="Quitar" onClick={() => { setSteps(draft.steps.filter((_, i) => i !== index)); setSpoken(`Quitaste el paso ${index + 1}.`); }}><Trash2 size={16} /></button>
                    </div>
                  )}
                </li>
              );
            })}
          </ol>
          {draft.steps.length === 0 && <p className="rounded-2xl border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">Agrega el primer paso. Para encenderla necesita al menos un mensaje o una tarea.</p>}

          {canEdit && (
            <section className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4" data-add-step>
              <SectionTitle>Agregar un paso</SectionTitle>
              {full ? <p className="text-xs text-slate-500">Ya tiene {options.max_steps} pasos, que es el máximo.</p> : (
                <div className="flex flex-wrap gap-2">
                  {stepTypesFor(options, about).map((type) => (
                    <button key={type.key} type="button" data-add={type.key} onClick={() => setEditing({ index: draft.steps.length, step: newStep(type.key as StepType, trigger, options), isNew: true })}
                      className="inline-flex items-center gap-1.5 rounded-xl border border-brand-soft bg-brand-soft/15 px-3 py-2 text-xs font-semibold text-brand-ink transition-colors hover:bg-brand-soft/30">
                      <Plus size={14} /> {type.label}
                    </button>
                  ))}
                </div>
              )}
            </section>
          )}
        </div>

        <aside className="space-y-4">
          <section className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4" data-flow-stats>
            <SectionTitle>Resultados del mes</SectionTitle>
            <dl className="space-y-2">
              {results.map(([label, value]) => <div key={label} className="flex items-baseline justify-between gap-3 text-sm"><dt className="text-slate-600">{label}</dt><dd className="font-bold text-slate-800">{value}</dd></div>)}
            </dl>
            <p className="text-xs text-slate-500">Las reservas y ventas se cuentan en los {stats?.booked_days ?? 7} días siguientes al mensaje. Las lecturas son aproximadas: no todas las personas las muestran.</p>
            {(stats?.stopped.length ?? 0) > 0 && (
              <div>
                <span className="block text-xs font-bold text-slate-700">Quienes salieron antes</span>
                <ul className="mt-1 space-y-1">{stats!.stopped.map((s) => <li key={s.reason} className="flex justify-between gap-3 text-xs text-slate-600"><span>{s.label}</span><span className="font-semibold">{s.total}</span></li>)}</ul>
              </div>
            )}
          </section>

          <section className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4" data-flow-cost>
            <SectionTitle>Costo aproximado del mes</SectionTitle>
            <dl className="space-y-2 text-sm">
              <div className="flex justify-between gap-3"><dt className="text-slate-600">Lo cobra Meta (WhatsApp)</dt><dd className="font-bold text-slate-800">{estimate?.whatsapp ? unitMoney(estimate.whatsapp, 'PEN') : '—'}</dd></div>
              <div className="flex justify-between gap-3"><dt className="text-slate-600">De tu saldo (correos)</dt><dd className="font-bold text-slate-800">{estimate?.email ? unitMoney(estimate.email, 'PEN') : '—'}</dd></div>
            </dl>
          </section>

          <section className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4" data-flow-rules>
            <SectionTitle>Reglas</SectionTitle>
            <div>
              <span className={labelClass}>Cuántas veces a la misma persona</span>
              <Select ariaLabel="Cuántas veces" clearable={false} disabled={!canEdit} value={draft.repeat} options={repeatOptions(draft.repeat)} onChange={(e) => setDraft({ ...draft, repeat: Number(e.target.value) })} />
            </div>
            <ul className="list-disc space-y-1.5 pl-4 text-xs text-slate-600">
              <li>Las promociones salen de {options.hours.from}:00 a {options.hours.until}:00 y solo a quienes las aceptaron.</li>
              <li>Nadie recibe más de un mensaje automático de promoción al día.</li>
              <li>Si no alcanza el saldo, el correo no sale, queda anotado como «Sin saldo» y la automatización sigue encendida.</li>
              {flow.replaces && <li>Al encenderla se apaga el aviso «{flow.replaces}», para que nadie reciba dos mensajes por lo mismo.</li>}
            </ul>
          </section>

          {flow.custom && canEdit && <button type="button" data-delete-flow onClick={() => setAsking('delete')} className="inline-flex items-center gap-1.5 px-1 text-xs font-bold text-rose-700 hover:underline"><Trash2 size={14} /> Borrar esta automatización</button>}
        </aside>
      </div>

      {editing && (
        <StepDrawer key={`${editing.index}-${editing.step.type}`} step={editing.step} title={options.step_types.find((t) => t.key === editing.step.type)?.label ?? 'Paso'} options={options} trigger={trigger} about={about} triggerKey={draft.trigger}
          onClose={() => setEditing(null)}
          onSave={(step) => { setSteps(editing.isNew ? [...draft.steps, step] : draft.steps.map((s, i) => (i === editing.index ? step : s))); setSpoken(editing.isNew ? `Agregaste el paso ${editing.index + 1}.` : `Cambiaste el paso ${editing.index + 1}.`); setEditing(null); }} />
      )}

      <FormDrawer isOpen={starting !== null} onClose={() => setStarting(null)} title="Empieza cuando" subtitle="Elige qué tiene que pasar" icon={<Workflow size={20} />}>
        {starting && (
          <form className="space-y-5" onSubmit={(e) => { e.preventDefault(); setDraft({ ...draft, trigger: starting.trigger, config: starting.config, repeat: starting.trigger === draft.trigger ? draft.repeat : options.triggers.find((t) => t.key === starting.trigger)?.repeat ?? draft.repeat }); setStarting(null); }}>
            <TriggerFields options={options} trigger={starting.trigger} config={starting.config} columns="" onTrigger={(key, config) => setStarting({ trigger: key, config })} onConfig={(config) => setStarting({ ...starting, config })} />
            <DrawerFooter look="modern" onCancel={() => setStarting(null)} submitLabel="Listo" submitData={{ 'data-save-trigger': true }} />
          </form>
        )}
      </FormDrawer>

      <TestDrawer isOpen={testing} id={id} steps={draft.steps} onClose={() => setTesting(false)} onStarted={(text) => { setTesting(false); setNotice(text); }} />
    </div>
  );
}

function TestDrawer({ isOpen, id, steps, onClose, onStarted }: { isOpen: boolean; id: string; steps: FlowStep[]; onClose: () => void; onStarted: (text: string) => void }) {
  const [sending, setSending] = useState(false);
  const [error, setError] = useState('');

  const start = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      setSending(true);
      setError('');
      const res = await api.post<{ email: string | null; phone: string | null }>(`/automations/${id}/test`, { steps });
      onStarted(`La prueba empezó. Los mensajes te llegan a ${[res.data.email, res.data.phone].filter(Boolean).join(' y al ')}.`);
    } catch (err) {
      setError(apiError(err, 'No se pudo empezar la prueba.'));
    } finally {
      setSending(false);
    }
  };

  return (
    <FormDrawer isOpen={isOpen} onClose={onClose} title="Probar conmigo" subtitle="Recorre todos los pasos en menos de un minuto" icon={<FlaskConical size={20} />}>
      <form className="space-y-4" onSubmit={start}>
        <ul className="list-disc space-y-2 pl-5 text-sm text-slate-600">
          <li>Los mensajes te llegan solo a ti, a tu correo y a tu celular.</li>
          <li>Cada espera dura 5 segundos.</li>
          <li>No crea tareas, no cambia etiquetas y no cuenta en los resultados.</li>
          {steps.some((s) => s.type === 'send' && s.channel !== 'email') && <li>Meta puede cobrarte los mensajes de WhatsApp de la prueba.</li>}
        </ul>
        <ErrorAlert message={error} />
        <DrawerFooter look="modern" onCancel={onClose} saving={sending} savingLabel="Enviando..." submitLabel="Empezar la prueba" submitData={{ 'data-start-test': true }} />
      </form>
    </FormDrawer>
  );
}
