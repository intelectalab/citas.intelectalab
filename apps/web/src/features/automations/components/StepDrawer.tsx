'use client';

import Link from 'next/link';
import { useState } from 'react';
import { Workflow } from 'lucide-react';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import Select from '@/app/components/common/Select';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import MessageFields from '@/features/messages/components/MessageFields';
import WhatsAppTemplateFields, { templateNameValid } from '@/features/messages/components/WhatsAppTemplateFields';
import { useVocabulary } from '@/hooks/useVocabulary';
import ConditionFields from './ConditionFields';
import { BUSINESS_WORDS, conditionReady, emptyCondition, UNIT_MINUTES, WAIT_UNITS, waitUnit, type FlowOptions, type FlowStep, type FlowTrigger, type FlowWords, type WaitUnit } from '../flows';

const COUPON_TOKEN = '[Cupón]';

interface StepDrawerProps {
  step: FlowStep;
  title: string;
  options: FlowOptions;
  trigger: FlowTrigger | undefined;
  about: string | null;
  triggerKey: string;
  words?: FlowWords;
  onClose: () => void;
  onSave: (step: FlowStep) => void;
}

export default function StepDrawer({ step: initial, title, options, trigger, about, triggerKey, words = BUSINESS_WORDS, onClose, onSave }: StepDrawerProps) {
  const vocab = useVocabulary();
  const [step, setStep] = useState<FlowStep>(initial);
  const [unit, setUnit] = useState<WaitUnit>(initial.type === 'task' ? ((initial.due_hours ?? 24) % 24 === 0 ? 'days' : 'hours') : waitUnit(initial.minutes ?? 0));
  const [amount, setAmount] = useState(String(initial.type === 'task' ? ((initial.due_hours ?? 24) * 60) / UNIT_MINUTES[(initial.due_hours ?? 24) % 24 === 0 ? 'days' : 'hours'] : (initial.minutes ?? 0) / UNIT_MINUTES[waitUnit(initial.minutes ?? 0)]));
  const [error, setError] = useState('');
  const set = (changes: Partial<FlowStep>) => setStep((current) => ({ ...current, ...changes }));

  const canNotice = trigger ? trigger.notice : step.purpose === 'notice';
  const withWhatsApp = step.type === 'send' && step.channel !== 'email';
  const withEmail = step.type === 'send' && step.channel !== 'whatsapp';
  const variables = (options.variables[triggerKey] ?? []).filter((v) => v.token !== COUPON_TOKEN || step.coupon_id);
  const minutes = Number(amount || 0) * UNIT_MINUTES[unit];

  const submit = (e: React.FormEvent) => {
    e.preventDefault();
    const usesCoupon = `${step.subject ?? ''}${step.body ?? ''}`.includes(COUPON_TOKEN) || (withWhatsApp && step.template?.params.includes('Cupón'));
    const problem =
      step.type === 'wait' && amount === '' ? 'Escribe cuánto se espera.'
      : step.type === 'wait' && step.mode !== 'appointment' && minutes < 1 ? 'La espera debe ser de al menos un minuto.'
      : step.type === 'wait' && minutes > 180 * 1440 ? 'La espera es de hasta 180 días.'
      : step.type === 'task' && !step.title?.trim() ? 'Escribe qué hay que hacer.'
      : step.type === 'tag' && !step.tag_id ? 'Elige la etiqueta.'
      : step.type === 'only_if' && step.what === 'condition' && (!step.condition || !conditionReady(step.condition)) ? 'Completa la condición.'
      : withWhatsApp && step.template?.name && !templateNameValid(step.template.name) ? 'Revisa el nombre de la plantilla.'
      : step.type === 'send' && !step.coupon_id && usesCoupon ? `El mensaje usa el dato ${COUPON_TOKEN}, pero no elegiste un cupón.`
      : '';
    if (problem) {
      setError(problem);
      return;
    }
    onSave(step.type === 'wait' ? { ...step, minutes } : step.type === 'task' ? { ...step, title: step.title?.trim(), due_hours: minutes / 60 } : step);
  };

  const time = (label: string, units: WaitUnit[]) => (
    <div className="flex items-center gap-2">
      <input aria-label={label} inputMode="numeric" className={`${inputClass} w-24`} value={amount} onChange={(e) => setAmount(e.target.value.replace(/\D/g, '').slice(0, 4))} />
      <div className="flex-1"><Select ariaLabel="Unidad" clearable={false} value={unit} options={WAIT_UNITS.filter((u) => units.includes(u.value))} onChange={(e) => setUnit(String(e.target.value) as WaitUnit)} /></div>
    </div>
  );

  return (
    <FormDrawer isOpen onClose={onClose} title={title} subtitle="El cambio queda en la automatización cuando guardas" icon={<Workflow size={20} />}>
      <div className="flex h-full flex-col justify-between">
        <form id="flow-step-form" onSubmit={submit} className="flex-1 space-y-5 overflow-y-auto pr-1 pb-4">
          {step.type === 'wait' && (
            <>
              {about === 'appointment' && (
                <div>
                  <span className={labelClass}>Qué espera</span>
                  <Select ariaLabel="Qué espera" clearable={false} value={step.mode === 'appointment' ? step.direction ?? 'before' : 'for'}
                    options={[{ value: 'for', label: 'Un tiempo' }, { value: 'before', label: `Hasta un tiempo antes de ${words.appointment}` }, { value: 'after', label: `Hasta un tiempo después de ${words.appointment}` }]}
                    onChange={(e) => set(e.target.value === 'for' ? { mode: 'for', direction: undefined } : { mode: 'appointment', direction: e.target.value === 'after' ? 'after' : 'before' })} />
                </div>
              )}
              <div><span className={labelClass}>Cuánto</span>{time('Cuánto espera', ['minutes', 'hours', 'days'])}</div>
              <p className="text-xs text-slate-500">Las promociones salen de {options.hours.from}:00 a {options.hours.until}:00. Si la espera termina fuera de esa hora, el mensaje sale al abrir el horario.</p>
            </>
          )}

          {step.type === 'send' && (
            <>
              <div>
                <span className={labelClass}>Qué es este mensaje</span>
                <Select ariaLabel="Qué es este mensaje" clearable={false} value={step.purpose ?? 'promo'} options={[...(canNotice ? [{ value: 'notice', label: 'Un aviso' }] : []), { value: 'promo', label: 'Una promoción' }]}
                  onChange={(e) => set(e.target.value === 'notice' ? { purpose: 'notice', coupon_id: null } : { purpose: 'promo' })} />
                <p className="mt-1 text-xs text-slate-500">{step.purpose === 'notice' ? words.noticeHint : words.promoHint}</p>
              </div>
              <div>
                <span className={labelClass}>Por dónde sale</span>
                <Select ariaLabel="Por dónde sale" clearable={false} value={step.channel ?? 'email'} options={[{ value: 'email', label: 'Correo' }, { value: 'whatsapp', label: 'WhatsApp' }, { value: 'both', label: 'WhatsApp y, si no se puede, correo' }]}
                  onChange={(e) => { const channel = String(e.target.value) as NonNullable<FlowStep['channel']>; set({ channel, template: channel === 'email' ? null : step.template ?? { name: '', language: 'es', params: ['Nombre'] } }); }} />
                {withWhatsApp && !options.whatsapp && <p className="mt-1 text-xs text-amber-700">{words.noWhatsApp}</p>}
              </div>
              {words.business && step.purpose !== 'notice' && (
                <div>
                  <span className={labelClass}>Cupón</span>
                  <Select ariaLabel="Cupón" placeholder="Sin cupón" value={step.coupon_id ?? ''} options={options.coupons.map((c) => ({ value: c.id, label: c.description ? `${c.code} · ${c.description}` : c.code }))} onChange={(e) => set({ coupon_id: String(e.target.value) || null })} />
                </div>
              )}
              {withWhatsApp && (
                <WhatsAppTemplateFields
                  idPrefix="flow-step"
                  template={step.template?.name ?? ''}
                  onTemplate={(name) => setStep((s) => ({ ...s, template: { ...(s.template ?? { language: 'es', params: [] }), name } }))}
                  language={step.template?.language ?? 'es'}
                  onLanguage={(language) => setStep((s) => ({ ...s, template: { ...(s.template ?? { name: '', params: [] }), language } }))}
                  params={step.template?.params ?? []}
                  onParams={(params) => setStep((s) => ({ ...s, template: { ...(s.template ?? { name: '', language: 'es' }), params } }))}
                  variables={variables.map((v) => ({ key: v.key, label: v.label }))}
                  approved={options.templates}
                  optOut={words.business}
                  hint="WhatsApp solo deja empezar una conversación con una plantilla aprobada por Meta."
                />
              )}
              {withEmail && (
                <MessageFields idPrefix="flow-step" required={false} subject={step.subject ?? ''} onSubject={(subject) => set({ subject })} body={step.body ?? ''} onBody={(body) => set({ body })} variables={variables} minHeight={160} previewable={words.business}
                  hint={`Cada dato se cambia por el de cada ${words.person ?? vocab.client.toLowerCase()}.`} />
              )}
            </>
          )}

          {step.type === 'stop_if' && (
            <div>
              <span className={labelClass}>Se detiene si</span>
              <Select ariaLabel="Se detiene si" clearable={false} value={step.what ?? ''} options={options.stops.filter((s) => !s.about || s.about === about).map((s) => ({ value: s.key, label: s.label }))} onChange={(e) => set({ what: String(e.target.value) })} />
              <p className="mt-1 text-xs text-slate-500">Se revisa al llegar a este paso. Quien ya lo hizo sale de la automatización.</p>
            </div>
          )}

          {step.type === 'only_if' && (
            <>
              <div>
                <span className={labelClass}>Qué se revisa</span>
                <Select ariaLabel="Qué se revisa" clearable={false} value={step.what ?? 'condition'}
                  options={[{ value: 'condition', label: `Un dato de su ficha` }, { value: 'accepts_promos', label: 'Acepta recibir promociones' }, ...(words.business && about === 'appointment' ? [{ value: 'rating_lte', label: 'Dejó una calificación baja' }] : [])]}
                  onChange={(e) => { const what = String(e.target.value); set({ what, condition: what === 'condition' ? step.condition ?? emptyCondition(options.conditions) : undefined, value: what === 'rating_lte' ? 3 : undefined }); }} />
              </div>
              {step.what === 'rating_lte' && (
                <div>
                  <span className={labelClass}>Estrellas</span>
                  <Select ariaLabel="Estrellas" clearable={false} value={step.value ?? 3} options={[1, 2, 3, 4, 5].map((n) => ({ value: n, label: `${n} o menos` }))} onChange={(e) => set({ value: Number(e.target.value) })} />
                </div>
              )}
              {step.what === 'condition' && step.condition && <ConditionFields condition={step.condition} fields={options.conditions} onChange={(condition) => set({ condition })} />}
              <p className="text-xs text-slate-500">Quien no cumple sale de la automatización y no recibe lo que sigue.</p>
            </>
          )}

          {step.type === 'task' && (
            <>
              <div>
                <label className={labelClass} htmlFor="flow-task-title">Qué hay que hacer *</label>
                <input id="flow-task-title" maxLength={words.taskLength} placeholder={words.taskPlaceholder} className={inputClass} value={step.title ?? ''} onChange={(e) => set({ title: e.target.value })} />
              </div>
              <div>
                <span className={labelClass}>Quién la hace</span>
                <Select ariaLabel="Quién la hace" placeholder="Cualquiera del equipo" value={step.assigned_to ?? ''} options={options.staff.map((s) => ({ value: s.id, label: s.name }))} onChange={(e) => set({ assigned_to: String(e.target.value) || null })} />
              </div>
              <div><span className={labelClass}>Plazo</span>{time('Plazo', ['hours', 'days'])}</div>
              <p className="text-xs text-slate-500">{words.taskHint}</p>
            </>
          )}

          {step.type === 'tag' && (
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <div><span className={labelClass}>Qué hace</span><Select ariaLabel="Qué hace" clearable={false} value={step.action ?? 'add'} options={[{ value: 'add', label: 'Poner la etiqueta' }, { value: 'remove', label: 'Quitar la etiqueta' }]} onChange={(e) => set({ action: e.target.value === 'remove' ? 'remove' : 'add' })} /></div>
              <div><span className={labelClass}>Etiqueta</span><Select ariaLabel="Etiqueta" placeholder="Elige" clearable={false} value={step.tag_id ?? ''} options={options.tags.map((t) => ({ value: t.id, label: t.name }))} onChange={(e) => set({ tag_id: String(e.target.value) })} /></div>
              {options.tags.length === 0 && <p className="text-xs text-slate-600 sm:col-span-2" data-no-tags>Aún no tienes etiquetas. Créalas en <Link href="/customers" className="font-semibold text-brand-accent hover:underline">Clientes</Link>, con el botón «Etiquetas», y vuelve a este paso.</p>}
            </div>
          )}

          {step.type === 'next' && <p className="text-sm text-slate-600">Si la persona no toma el turno, se le ofrece a quien sigue en la lista de espera y para ella empieza desde el primer paso.</p>}

          <ErrorAlert message={error} />
        </form>
        <DrawerFooter look="modern" onCancel={onClose} form="flow-step-form" submitLabel="Listo" submitData={{ 'data-save-step': true }} />
      </div>
    </FormDrawer>
  );
}
