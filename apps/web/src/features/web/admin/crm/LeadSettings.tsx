'use client';

import { useEffect, useState } from 'react';
import { Loader2, Plus, Trash2 } from 'lucide-react';
import { api } from '@/lib/axios';
import type { SitioSchemas } from '@/types/panel';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import OptionCard from '@/app/components/common/OptionCard';
import SectionTitle from '@/app/components/common/SectionTitle';
import TimeField from '@/app/components/common/TimeField';
import { ErrorAlert, LoadError } from '@/app/components/common/Alert';
import { inputClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import { Labeled, SaveButton, ghost } from './ui';

type SettingsData = SitioSchemas['LeadSettingsData'];
type Settings = SitioSchemas['LeadSettings'];
type Recipients = SitioSchemas['LeadRecipients'];

const DAYS = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];
const POINTS: [keyof Settings['points'], string][] = [['demo', 'Pidió una demostración'], ['trial', 'Está en prueba'], ['responded', 'Ya respondió'], ['team', 'Tiene equipo'], ['plan', 'Le interesa un plan alto'], ['idle', 'Lleva días sin moverse']];

function Numeric({ label, value, onChange, id }: { label: string; value: number | null; onChange: (value: number) => void; id: string }) {
  const [text, setText] = useState(value === null ? '' : String(value));
  const change = (next: string) => {
    if (!/^-?\d*$/.test(next)) return;
    setText(next);
    if (/\d/.test(next)) onChange(Number(next));
  };
  return <Labeled label={label} htmlFor={id}><input id={id} value={text} onChange={(e) => change(e.target.value)} onBlur={() => setText(value === null ? '' : String(value))} className={inputClass} /></Labeled>;
}

export default function LeadSettings({ mode, onSaved }: { mode: 'recipients' | 'settings'; onSaved: (message: string) => void }) {
  const [data, setData] = useState<SettingsData | null>(null);
  const [recipients, setRecipients] = useState<Recipients>({ mode: 'person', user_id: null, whatsapp: false, email: true });
  const [settings, setSettings] = useState<Settings | null>(null);
  const [loadError, setLoadError] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [tries, setTries] = useState(0);

  useEffect(() => {
    let live = true;
    api.get<SettingsData>('/admin/web/leads/settings').then((res) => {
      if (!live) return;
      setLoadError('');
      setData(res.data);
      setSettings(res.data.settings);
      if (res.data.recipients) setRecipients(res.data.recipients);
    }).catch((err) => { if (live) setLoadError(apiError(err, 'No se pudieron cargar los ajustes.')); });
    return () => { live = false; };
  }, [tries]);

  const save = async (event: React.FormEvent) => {
    event.preventDefault();
    try {
      setBusy(true);
      setError('');
      await api.put('/admin/web/leads/settings', mode === 'recipients' ? { recipients } : { settings });
      onSaved(mode === 'recipients' ? 'Quedó guardado quién recibe los pedidos.' : 'Ajustes guardados.');
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally { setBusy(false); }
  };

  if (loadError) return <LoadError message={loadError} onRetry={() => setTries(tries + 1)} />;
  if (!data || !settings) return <Loader2 className="animate-spin text-slate-500" />;

  if (mode === 'recipients') {
    const person = data.team.find((user) => user.value === recipients.user_id);
    return (
      <form className="space-y-5" data-recipients-form onSubmit={save}>
        <p className="text-sm text-slate-600">Cuando alguien pide una demostración desde la página, el pedido le llega a quien elijas aquí.{!data.recipients && ' Por ahora no está configurado: se avisa a todos los administradores.'}</p>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3" role="group" aria-label="A quién le llegan">
          {([['person', 'Una persona', 'Siempre la misma'], ['turns', 'Por turnos', 'Se reparten entre los administradores']] as const).map(([value, title, text]) => (
            <OptionCard key={value} type="button" aria-pressed={recipients.mode === value} selected={recipients.mode === value} onClick={() => setRecipients({ ...recipients, mode: value })} className="text-left p-4 rounded-xl border cursor-pointer"><span className="block text-sm font-bold text-brand-ink">{title}</span><span className="block text-xs text-slate-500">{text}</span></OptionCard>
          ))}
        </div>
        {recipients.mode === 'person' && <Labeled label="Persona"><Select ariaLabel="Persona que recibe los pedidos" clearable={false} value={recipients.user_id ?? ''} onChange={(e) => setRecipients({ ...recipients, user_id: String(e.target.value) || null })} options={data.team} placeholder="Elige a la persona" /></Labeled>}
        <div className="space-y-3">
          <SectionTitle>Cómo se le avisa</SectionTitle>
          <div className="flex items-center justify-between gap-3 text-sm"><span><span className="block font-semibold text-slate-700">Correo</span>{!data.channels.email && <span className="block text-xs text-amber-800">El correo de la plataforma aún no está configurado.</span>}</span><Switch label="Avisar por correo" checked={recipients.email} onChange={(email) => setRecipients({ ...recipients, email })} /></div>
          <div className="flex items-center justify-between gap-3 text-sm"><span><span className="block font-semibold text-slate-700">WhatsApp</span>{recipients.whatsapp && !data.channels.whatsapp && <span className="block text-xs text-amber-800">El WhatsApp de la plataforma aún no está conectado: mientras tanto, usa también el correo.</span>}{recipients.whatsapp && person && !person.phone && <span className="block text-xs text-amber-800">{person.label} no tiene celular en su cuenta.</span>}</span><Switch label="Avisar por WhatsApp" checked={recipients.whatsapp} onChange={(whatsapp) => setRecipients({ ...recipients, whatsapp })} /></div>
          <p className="text-xs text-slate-500">Además, siempre le aparece en la campana.</p>
        </div>
        <ErrorAlert message={error} />
        <SaveButton busy={busy} name="recipients" disabled={(recipients.mode === 'person' && !recipients.user_id) || (!recipients.email && !recipients.whatsapp)}>Guardar</SaveButton>
      </form>
    );
  }

  const set = (values: Partial<Settings>) => setSettings({ ...settings, ...values });
  const listOf = <T,>(list: T[], index: number, value: T) => list.map((item, i) => (i === index ? value : item));

  return (
    <form className="space-y-6" data-crm-settings-form onSubmit={save}>
      <section className="space-y-3">
        <SectionTitle>Interés</SectionTitle>
        <p className="text-xs text-slate-500">Cada señal suma o resta puntos. Con la suma se decide si está caliente, tibio o frío.</p>
        <div className="grid grid-cols-1 min-[420px]:grid-cols-2 gap-3">
          {POINTS.map(([key, label]) => <Numeric key={key} id={`points-${key}`} label={label} value={settings.points[key]} onChange={(value) => set({ points: { ...settings.points, [key]: value } })} />)}
          <Numeric id="team-min" label="Equipo: desde cuántas personas" value={settings.team_min} onChange={(team_min) => set({ team_min })} />
          <Numeric id="plan-min" label="Plan alto: desde cuánto al mes" value={settings.plan_min} onChange={(plan_min) => set({ plan_min })} />
          <Numeric id="idle-days" label="Días sin moverse" value={settings.idle_days} onChange={(idle_days) => set({ idle_days })} />
          <Numeric id="warm-from" label="Tibio desde" value={settings.warm_from} onChange={(warm_from) => set({ warm_from })} />
          <Numeric id="hot-from" label="Caliente desde" value={settings.hot_from} onChange={(hot_from) => set({ hot_from })} />
        </div>
      </section>
      <section className="space-y-3">
        <SectionTitle>Motivos de pérdida</SectionTitle>
        {settings.lost_reasons.map((reason, index) => (
          <div key={index} className="flex gap-2"><input aria-label={`Motivo ${index + 1}`} maxLength={80} value={reason} onChange={(e) => set({ lost_reasons: listOf(settings.lost_reasons, index, e.target.value) })} className={inputClass} /><button type="button" aria-label={`Quitar motivo ${reason}`} disabled={settings.lost_reasons.length < 2} onClick={() => set({ lost_reasons: settings.lost_reasons.filter((_, i) => i !== index) })} className="p-2 text-slate-500 hover:text-rose-700 disabled:opacity-40 cursor-pointer"><Trash2 size={16} /></button></div>
        ))}
        <button type="button" onClick={() => set({ lost_reasons: [...settings.lost_reasons, ''] })} className={ghost}><Plus size={14} /> Agregar motivo</button>
      </section>
      <section className="space-y-3">
        <SectionTitle>Plazos</SectionTitle>
        <div className="grid grid-cols-1 min-[420px]:grid-cols-2 gap-3">
          <Numeric id="proposal-days" label="Días que vale una propuesta" value={settings.proposal_days} onChange={(proposal_days) => set({ proposal_days })} />
          <Numeric id="proposal-task" label="Días para preguntar por ella" value={settings.proposal_task_days} onChange={(proposal_task_days) => set({ proposal_task_days })} />
          <Numeric id="lost-days" label="Días para volver a un perdido" value={settings.lost_reminder_days} onChange={(lost_reminder_days) => set({ lost_reminder_days })} />
          <Numeric id="demo-hours" label="Horas para responder una demostración" value={settings.demo_wait_hours} onChange={(demo_wait_hours) => set({ demo_wait_hours })} />
        </div>
      </section>
      <section className="space-y-3">
        <SectionTitle>Horario de atención</SectionTitle>
        <p className="text-xs text-slate-500">La página de demostración ofrece solo estos días y horas, sin feriados. El plazo para responder también corre dentro de este horario.</p>
        <ul className="divide-y divide-slate-100" data-attention-days>
          {DAYS.map((label, index) => {
            const day = index + 1;
            const row = settings.attention.find((item) => item.day === day);
            const change = (values: Partial<Settings['attention'][number]>) => set({ attention: settings.attention.map((item) => (item.day === day ? { ...item, ...values } : item)) });
            const toggle = (on: boolean) => set({ attention: on ? [...settings.attention, { day, from: settings.attention[0]?.from ?? '09:00', to: settings.attention[0]?.to ?? '18:00' }].sort((a, b) => a.day - b.day) : settings.attention.filter((item) => item.day !== day) });
            return (
              <li key={label} className="flex flex-wrap items-center gap-x-3 gap-y-2 py-2.5" data-attention-day={day}>
                <Switch label={`Atienden el ${label.toLowerCase()}`} checked={Boolean(row)} disabled={Boolean(row) && settings.attention.length === 1} onChange={toggle} />
                <span className="w-24 text-sm font-semibold text-slate-700">{label}</span>
                {row ? (
                  <span className="flex items-center gap-2 text-sm text-slate-600">
                    <TimeField size="compact" ariaLabel={`${label}, desde`} value={row.from} onChange={(from) => change({ from })} /> a <TimeField size="compact" ariaLabel={`${label}, hasta`} value={row.to} onChange={(to) => change({ to })} />
                  </span>
                ) : <span className="text-sm text-slate-500">Cerrado</span>}
              </li>
            );
          })}
        </ul>
      </section>
      <section className="space-y-3">
        <SectionTitle>Textos para escribirles</SectionTitle>
        <p className="text-xs text-slate-500">Puedes usar {'{nombre}'}, {'{negocio}'} y {'{producto}'}: se cambian solos por los datos de cada uno.</p>
        {settings.templates.map((template, index) => (
          <div key={index} className="space-y-2 p-3 rounded-xl border border-slate-200">
            <div className="flex gap-2"><input aria-label={`Nombre del texto ${index + 1}`} maxLength={60} value={template.name} onChange={(e) => set({ templates: listOf(settings.templates, index, { ...template, name: e.target.value }) })} className={inputClass} /><button type="button" aria-label={`Quitar texto ${template.name}`} onClick={() => set({ templates: settings.templates.filter((_, i) => i !== index) })} className="p-2 text-slate-500 hover:text-rose-700 cursor-pointer"><Trash2 size={16} /></button></div>
            <textarea aria-label={`Texto ${index + 1}`} rows={3} maxLength={1000} value={template.body} onChange={(e) => set({ templates: listOf(settings.templates, index, { ...template, body: e.target.value }) })} className={inputClass} />
          </div>
        ))}
        <button type="button" disabled={settings.templates.length >= 15} onClick={() => set({ templates: [...settings.templates, { name: '', body: '' }] })} className={ghost}><Plus size={14} /> Agregar texto</button>
      </section>
      <ErrorAlert message={error} />
      <SaveButton busy={busy} name="settings">Guardar ajustes</SaveButton>
    </form>
  );
}
