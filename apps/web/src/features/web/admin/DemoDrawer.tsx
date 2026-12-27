'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { Loader2, Plus, Trash2 } from 'lucide-react';
import type { SitioSchemas } from '@/types/panel';
import { api } from '@/lib/axios';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import TimeField from '@/app/components/common/TimeField';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import { TextInput, plainButton, primaryButton } from './siteForm';

type Values = SitioSchemas['DemoPageValues'];
type Slot = keyof Values['slots'];

const SLOTS: [Slot, string][] = [['morning', 'Mañana'], ['noon', 'Mediodía'], ['afternoon', 'Tarde']];

function Lines({ label, items, max, limit, onChange }: { label: string; items: string[]; max: number; limit: number; onChange: (items: string[]) => void }) {
  return (
    <fieldset className="space-y-2">
      <legend className={labelClass}>{label}</legend>
      {items.map((item, index) => <div key={index} className="flex gap-2"><input aria-label={`${label}, ${index + 1}`} maxLength={max} value={item} onChange={(e) => onChange(items.map((old, at) => (at === index ? e.target.value : old)))} className={inputClass} /><button type="button" aria-label={`Quitar línea ${index + 1}`} onClick={() => onChange(items.filter((_, at) => at !== index))} className="grid h-11 w-11 shrink-0 place-items-center rounded-lg text-slate-600 hover:bg-rose-50 hover:text-rose-700 cursor-pointer"><Trash2 size={16} /></button></div>)}
      {items.length < limit && <button type="button" onClick={() => onChange([...items, ''])} className={plainButton}><Plus size={15} /> Agregar</button>}
    </fieldset>
  );
}

export default function DemoDrawer({ onClose, onSaved }: { onClose: () => void; onSaved: (message: string) => void }) {
  const [values, setValues] = useState<Values | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    api.get<SitioSchemas['DemoPageForm']>('/admin/site/demo').then((res) => setValues(res.data.values)).catch((err) => setError(apiError(err, 'No se pudieron cargar los textos.')));
  }, []);

  const send = async (restore: boolean) => {
    if (!values) return;
    try {
      setBusy(true);
      setError('');
      if (restore) {
        const res = await api.delete<SitioSchemas['DemoPageForm']>('/admin/site/demo');
        setValues(res.data.values);
      } else {
        await api.put('/admin/site/demo', { ...values, points: values.points.filter((line) => line.trim()), prepare: values.prepare.filter((line) => line.trim()), faq: values.faq.filter((item) => item.q.trim() || item.a.trim()) });
        onSaved('Página de demostración guardada. El sitio la muestra en menos de un minuto.');
        onClose();
      }
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <FormDrawer isOpen onClose={onClose} title="Página de demostración" subtitle="Lo que se lee en /demostracion" maxWidth="max-w-2xl">
      <ErrorAlert message={error} />
      {!values ? !error && <Loader2 className="animate-spin text-slate-500" /> : (
        <form onSubmit={(e) => { e.preventDefault(); void send(false); }} className="space-y-5" data-demo-texts>
          <TextInput label="Título" value={values.title} onChange={(title) => setValues({ ...values, title })} max={120} hint="{producto} se cambia por el nombre del sistema" />
          <TextInput label="Texto" value={values.text} onChange={(text) => setValues({ ...values, text })} max={300} area hint="{minutos} se cambia por la duración" />
          <Lines label="Puntos de la portada" items={values.points} max={120} limit={3} onChange={(points) => setValues({ ...values, points })} />
          <div><label className={labelClass} htmlFor="demo-minutes">Duración en minutos</label><input id="demo-minutes" type="number" min={10} max={90} required value={values.minutes} onChange={(e) => setValues({ ...values, minutes: Number(e.target.value) })} className={`${inputClass} max-w-32`} /></div>
          <fieldset className="space-y-2">
            <legend className={labelClass}>Partes del día</legend>
            {SLOTS.map(([slot, label]) => <div key={slot} className="flex flex-wrap items-center gap-2 text-sm text-slate-700"><span className="w-24 font-semibold">{label}</span><TimeField size="compact" ariaLabel={`${label}, desde`} value={values.slots[slot].from} onChange={(from) => setValues({ ...values, slots: { ...values.slots, [slot]: { ...values.slots[slot], from } } })} /> a <TimeField size="compact" ariaLabel={`${label}, hasta`} value={values.slots[slot].to} onChange={(to) => setValues({ ...values, slots: { ...values.slots, [slot]: { ...values.slots[slot], to } } })} /></div>)}
            <p className="text-xs text-slate-500">La página las recorta al horario de atención de cada día, que se cambia en <Link href="/admin/leads" className="font-semibold text-brand-ink underline underline-offset-2">Interesados</Link>.</p>
          </fieldset>
          <fieldset className="space-y-3"><legend className={labelClass}>Las tres etapas</legend>{values.steps.map((step, index) => { const change = (part: Partial<typeof step>) => setValues({ ...values, steps: values.steps.map((old, at) => (at === index ? { ...old, ...part } : old)) }); return <div key={index} className="space-y-2 border-l-2 border-slate-200 pl-3"><TextInput label={`Etapa ${index + 1}`} value={step.title} onChange={(title) => change({ title })} max={80} /><TextInput label="Qué pasa" value={step.text} onChange={(text) => change({ text })} max={240} area /></div>; })}</fieldset>
          <Lines label="Qué tener a la mano" items={values.prepare} max={160} limit={5} onChange={(prepare) => setValues({ ...values, prepare })} />
          <fieldset className="space-y-3"><legend className={labelClass}>Preguntas</legend>{values.faq.map((item, index) => { const change = (part: Partial<typeof item>) => setValues({ ...values, faq: values.faq.map((old, at) => (at === index ? { ...old, ...part } : old)) }); return <div key={index} className="space-y-2 border-l-2 border-slate-200 pl-3"><TextInput label={`Pregunta ${index + 1}`} value={item.q} onChange={(q) => change({ q })} max={200} /><TextInput label="Respuesta" value={item.a} onChange={(a) => change({ a })} max={1000} area /><button type="button" onClick={() => setValues({ ...values, faq: values.faq.filter((_, at) => at !== index) })} className={plainButton}><Trash2 size={15} /> Quitar pregunta</button></div>; })}{values.faq.length < 8 && <button type="button" onClick={() => setValues({ ...values, faq: [...values.faq, { q: '', a: '' }] })} className={plainButton}><Plus size={15} /> Agregar pregunta</button>}</fieldset>
          <TextInput label="Título del cierre" value={values.closing_title} onChange={(closing_title) => setValues({ ...values, closing_title })} max={120} />
          <TextInput label="Texto del cierre" value={values.closing_text} onChange={(closing_text) => setValues({ ...values, closing_text })} max={300} area />
          <ErrorAlert message={error} />
          <div className="flex flex-wrap gap-2"><button type="submit" disabled={busy} className={`${primaryButton} flex-1`}>{busy && <Loader2 size={16} className="animate-spin" />} Guardar y mostrar</button><button type="button" disabled={busy} onClick={() => void send(true)} className={plainButton}>Volver a los textos originales</button></div>
        </form>
      )}
    </FormDrawer>
  );
}
