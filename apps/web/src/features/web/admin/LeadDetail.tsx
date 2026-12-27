'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { useSearchParams } from 'next/navigation';
import { ArrowRightLeft, CalendarClock, CalendarPlus, Check, FileText, Loader2, Pencil, RotateCcw, Trash2 } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import Badge from '@/app/components/common/Badge';
import BackLink from '@/app/components/common/BackLink';
import Select from '@/app/components/common/Select';
import SectionTitle from '@/app/components/common/SectionTitle';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { ErrorAlert, LoadError, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import { NO_OPTIONS, isConflict, STAGE_LABEL, STAGE_TONE, addDays, card, daysText, isLate, limaDay, limaTime, money, shortWhen, when, type LeadDetailData, type LeadOptions, type LeadProposal, type LeadTask, type Stage } from './leads';
import { DateTimeFields, InterestBadge, Labeled, LostForm, SaveButton, TaskForm, ghost, type LostValues, type TaskValues } from './crm/ui';
import LeadActivity, { type WriteKind } from './crm/LeadActivity';
import LeadProposalForm from './crm/LeadProposalForm';

type Panel = '' | 'edit' | 'lost' | 'demo' | 'task' | 'proposal';

const PATH: Stage[] = ['new', 'contacted', 'demo', 'trial', 'paid'];
const PROPOSAL_STATE: Record<LeadProposal['state'], string> = { sent: 'Sin abrir', seen: 'La abrió', used: 'Creó su cuenta con ella', expired: 'Venció' };
const iconButton = 'p-2 rounded-lg text-slate-500 hover:text-brand-ink hover:bg-slate-100 cursor-pointer disabled:opacity-50';

export default function LeadDetail({ id }: { id: string }) {
  const search = useSearchParams();
  const { user } = useAuth();
  const [data, setData] = useState<LeadDetailData | null>(null);
  const [options, setOptions] = useState<LeadOptions>(NO_OPTIONS);
  const [loadError, setLoadError] = useState('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [panel, setPanel] = useState<Panel>('');
  const [write, setWrite] = useState<WriteKind>(search.get('escribir') === 'whatsapp' ? 'whatsapp' : 'note');
  const [editing, setEditing] = useState<LeadTask | null>(null);
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState('');
  const [form, setForm] = useState({ name: '', phone: '', email: '', business: '', business_type: '', professionals: '', plan_id: '', monthly_value: '' });
  const [demo, setDemo] = useState({ day: '', time: '' });

  const load = useCallback(() => {
    api.get<LeadDetailData>(`/admin/web/leads/${id}`).then((res) => {
      setLoadError('');
      setData(res.data);
      setOptions({ ...NO_OPTIONS, ...Object.fromEntries(Object.keys(NO_OPTIONS).map((key) => [key, res.data[key as keyof LeadOptions] ?? []])) } as LeadOptions);
    }).catch((err) => setLoadError(apiError(err, 'No se pudo cargar el interesado.')));
  }, [id]);

  useEffect(() => { load(); }, [load]);

  if (!data) {
    return <div className="space-y-4"><BackLink href="/admin/funnel">Interesados</BackLink><LoadError message={loadError} onRetry={load} />{!loadError && <Loader2 className="animate-spin text-slate-500" />}</div>;
  }

  const { lead, events, tasks, proposals, writing } = data;
  const open = (next: Panel) => { setFormError(''); setPanel(next); };

  const run = async (request: () => Promise<{ data: unknown }>, message: string, fallback: string, reload = false) => {
    try {
      setBusy(true);
      setError('');
      setFormError('');
      setNotice('');
      const res = await request();
      if (reload) load();
      else setData(res.data as LeadDetailData);
      setPanel('');
      setNotice(message);
    } catch (err) {
      const text = apiError(err, fallback);
      if (isConflict(err)) { setPanel(''); setError(text); load(); } else if (panel) setFormError(text);
      else setError(text);
    } finally { setBusy(false); }
  };

  const move = (stage: Stage, lost?: LostValues) => {
    if (stage === 'lost' && !lost) { open('lost'); return; }
    void run(() => api.put(`/admin/web/leads/${id}/stage`, { stage, from: lead.stage, ...lost }), `Pasó a ${STAGE_LABEL[stage]}.`, 'No se pudo cambiar la etapa.');
  };
  const update = (values: Record<string, unknown>, message: string) => run(() => api.put(`/admin/web/leads/${id}`, values), message, 'No se pudo guardar.');
  const saveTask = (values: TaskValues) => run(() => (editing ? api.put(`/admin/web/lead-tasks/${editing.id}`, values) : api.post(`/admin/web/leads/${id}/tasks`, values)), editing ? 'Tarea cambiada.' : 'Tarea agregada.', 'No se pudo guardar la tarea.', true);
  const toggleTask = (task: LeadTask) => run(() => api.put(`/admin/web/lead-tasks/${task.id}`, { done: !task.done_at }), task.done_at ? 'La tarea está pendiente otra vez.' : 'Tarea hecha.', 'No se pudo cambiar la tarea.', true);
  const removeTask = (task: LeadTask) => run(() => api.delete(`/admin/web/lead-tasks/${task.id}`), 'Tarea eliminada.', 'No se pudo eliminar la tarea.', true);

  const startEdit = () => {
    setForm({ name: lead.name, phone: lead.phone ?? '', email: lead.email ?? '', business: lead.business ?? '', business_type: lead.business_type ?? '', professionals: lead.professionals ? String(lead.professionals) : '', plan_id: lead.plan_id ?? '', monthly_value: lead.monthly_value ?? '' });
    open('edit');
  };
  const saveEdit = (event: React.FormEvent) => {
    event.preventDefault();
    const { monthly_value, ...rest } = form;
    const values: Record<string, unknown> = Object.fromEntries(Object.entries(rest).map(([key, value]) => [key, value.trim() || null]));
    if (form.plan_id === (lead.plan_id ?? '') || monthly_value !== (lead.monthly_value ?? '')) values.monthly_value = monthly_value.trim() || null;
    void update(values, 'Datos guardados.');
  };
  const startDemo = () => {
    setDemo({ day: lead.demo_at ? limaDay(lead.demo_at) : lead.demo_preferred_on && lead.demo_preferred_on >= limaDay() ? lead.demo_preferred_on : '', time: lead.demo_at ? limaTime(lead.demo_at) : '' });
    open('demo');
  };
  const field = (key: keyof typeof form) => ({ value: form[key], onChange: (e: { target: { value: string | number } }) => setForm({ ...form, [key]: String(e.target.value) }) });

  const position = PATH.indexOf(lead.stage);
  const pending = tasks.filter((task) => !task.done_at);
  const finished = tasks.filter((task) => task.done_at);
  const facts: [string, string | null | undefined][] = [
    ['Celular', lead.phone], ['Correo', lead.email], ['Personas que atienden', lead.professionals ? String(lead.professionals) : null],
    ['Plan que le interesa', lead.plan_name], ['Valor al mes', lead.monthly_value ? money(lead.currency_symbol, lead.monthly_value) : null],
    ['Prefiere la demostración', lead.demo_preferred_text], ['Demostración', lead.demo_at ? when(lead.demo_at) : null],
    ['Canal', lead.channel_label], ['Fuente', lead.source_label], ['Campaña', [lead.utm.source, lead.utm.medium, lead.utm.campaign].filter(Boolean).join(' · ')],
    ['Cupón', lead.coupon], ['Cómo nos conoció', lead.heard_from_label], ['Artículo del blog', lead.utm.post],
    ['Llegó', when(lead.created_at)], ['Empezó la prueba', when(lead.trial_at)], ['Pagó', when(lead.paid_at)], ['Motivo de pérdida', lead.lost_reason],
  ];

  return (
    <div className="space-y-5 pb-10 font-sans" data-lead-detail>
      <BackLink href="/admin/funnel">Interesados</BackLink>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="min-w-0">
          <h1 className="text-2xl font-black text-brand-ink tracking-tight break-words">{lead.name}</h1>
          <p className="text-sm text-slate-500">{lead.business ?? 'Sin negocio anotado'}{lead.business_type_name ? ` · ${lead.business_type_name}` : ''}</p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          {(lead.stage === 'demo' || lead.moves.includes('demo')) && <button type="button" data-set-demo onClick={startDemo} className={ghost}><CalendarClock size={14} /> {lead.demo_at ? 'Cambiar demostración' : 'Fijar demostración'}</button>}
          {!lead.tenant_id && <button type="button" data-new-proposal onClick={() => open('proposal')} className={ghost}><FileText size={14} /> Enviar propuesta</button>}
          <button type="button" data-new-task onClick={() => { setEditing(null); open('task'); }} className={ghost}><CalendarPlus size={14} /> Nueva tarea</button>
        </div>
      </div>

      <div aria-live="polite" className="space-y-2"><SuccessAlert message={notice} /><ErrorAlert message={error} /></div>

      <section className={`${card} p-4 sm:p-5 space-y-3`} data-stage-bar>
        <div className="flex flex-wrap items-center justify-between gap-3">
          <span className="flex flex-wrap items-center gap-2"><Badge tone={STAGE_TONE[lead.stage]} bold>{lead.stage_label}</Badge><span className="text-xs text-slate-500">{daysText(lead.days_in_stage)}</span></span>
          {lead.moves.length > 0 && <div className="w-full min-[420px]:w-52" data-lead-stage><Select ariaLabel="Mover a otra etapa" placeholder="Mover a…" clearable={false} disabled={busy} value="" onChange={(e) => { if (e.target.value) move(e.target.value as Stage); }} options={lead.moves.map((stage) => ({ value: stage, label: STAGE_LABEL[stage as Stage] }))} /></div>}
        </div>
        <ol className="grid grid-cols-5 gap-1.5" aria-label="Avance">
          {PATH.map((stage, index) => <li key={stage} aria-current={stage === lead.stage ? 'step' : undefined}><span className={`block h-1.5 rounded-full ${position >= index ? 'bg-brand-accent' : 'bg-slate-200'}`} /><span className={`hidden sm:block mt-1 text-xs ${stage === lead.stage ? 'font-bold text-brand-ink' : 'text-slate-500'}`}>{STAGE_LABEL[stage]}</span></li>)}
        </ol>
        <p className="text-xs text-slate-500">{lead.paid_at ? 'Ya pagó su plan: la etapa queda fija.' : '«En prueba» y «Pagó» cambian solas cuando se registra y paga.'}</p>
      </section>

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-5 items-start">
        <div className="space-y-5 min-w-0">
          <section className={`${card} p-4 sm:p-5 space-y-3 text-sm`} data-lead-data>
            <div className="flex items-center justify-between"><SectionTitle>Datos</SectionTitle><button type="button" aria-label="Editar datos" title="Editar datos" data-edit-lead onClick={startEdit} className={iconButton}><Pencil size={16} /></button></div>
            <Labeled label="Responsable"><Select ariaLabel="Responsable" disabled={busy} value={lead.owner_id ?? ''} onChange={(e) => { const owner = String(e.target.value); if (owner !== (lead.owner_id ?? '')) void update({ owner_id: owner || null }, owner ? 'Responsable cambiado. Sus tareas pendientes también pasaron.' : 'Quedó sin responsable.'); }} options={options.owners} placeholder="Sin responsable" /></Labeled>
            <dl className="space-y-2">{facts.filter(([, value]) => value).map(([label, value]) => <div key={label} className="flex justify-between gap-3"><dt className="text-slate-500">{label}</dt><dd className="font-semibold text-slate-800 text-right break-words min-w-0">{value}</dd></div>)}</dl>
            {lead.tenant_id && <Link href={`/admin/tenants/${lead.tenant_id}`} className="inline-block font-bold text-brand-accent hover:text-brand-ink">Ver su empresa: {lead.tenant_name}</Link>}
          </section>

          {lead.interest && (
            <section className={`${card} p-4 sm:p-5 space-y-3 text-sm`} data-lead-interest>
              <div className="flex items-center justify-between gap-2"><SectionTitle>Interés</SectionTitle><InterestBadge lead={lead} /></div>
              {lead.score_reasons.length ? <ul className="list-disc pl-5 space-y-1 text-slate-600">{lead.score_reasons.map((reason) => <li key={reason}>{reason}</li>)}</ul> : <p className="text-slate-500">Todavía no hay señales de interés.</p>}
            </section>
          )}

          <section className={`${card} p-4 sm:p-5 space-y-3 text-sm`} data-lead-task-list>
            <SectionTitle>Tareas</SectionTitle>
            {pending.length === 0 && <p className="text-slate-500">No tiene tareas pendientes.</p>}
            <ul className="space-y-3">
              {[...pending, ...finished.slice(0, 5)].map((task) => (
                <li key={task.id} data-task={task.id} className="flex items-start gap-1">
                  <span className="flex-1 min-w-0"><span className={`block font-semibold break-words ${task.done_at ? 'text-slate-500 line-through' : 'text-slate-800'}`}>{task.title}</span><span className={`block text-xs ${!task.done_at && isLate(task.due_at) ? 'font-semibold text-rose-700' : 'text-slate-500'}`}>{task.done_at ? `Hecha: ${shortWhen(task.done_at)}` : `${shortWhen(task.due_at)}${isLate(task.due_at) ? ' (vencida)' : ''}`} · {task.owner_name ?? 'Sin responsable'}</span></span>
                  <button type="button" disabled={busy} aria-label={`${task.done_at ? 'Volver a abrir' : 'Marcar hecha'}: ${task.title}`} title={task.done_at ? 'Volver a abrir' : 'Hecha'} onClick={() => toggleTask(task)} className={iconButton}>{task.done_at ? <RotateCcw size={15} /> : <Check size={15} />}</button>
                  {!task.done_at && <button type="button" aria-label={`Cambiar tarea: ${task.title}`} title="Cambiar" onClick={() => { setEditing(task); open('task'); }} className={iconButton}><Pencil size={15} /></button>}
                  {!task.done_at && <button type="button" disabled={busy} aria-label={`Eliminar tarea: ${task.title}`} title="Eliminar" onClick={() => removeTask(task)} className={iconButton}><Trash2 size={15} /></button>}
                </li>
              ))}
            </ul>
          </section>

          <section className={`${card} p-4 sm:p-5 space-y-3 text-sm`} data-lead-proposals>
            <SectionTitle>Propuestas</SectionTitle>
            {proposals.length === 0 ? <p className="text-slate-500">Aún no le enviaste una propuesta.</p> : (
              <ul className="space-y-3">{proposals.map((item) => <li key={item.id}><span className="block font-semibold text-slate-800">{item.plan_name}, {item.cycle === 'yearly' ? 'un año' : 'mes a mes'}: {money(item.currency_symbol, item.amount)}</span><span className="block text-xs text-slate-500">{when(item.created_at)} · {PROPOSAL_STATE[item.state]}{item.coupon_code ? ` · Cupón ${item.coupon_code}` : ''}</span></li>)}</ul>
            )}
          </section>
        </div>

        <div className="lg:col-span-2 min-w-0">
          <LeadActivity lead={lead} events={events} nextCursor={data.next_cursor} writing={writing} kind={write} onKind={setWrite} onSaved={(next) => { setData(next); setError(''); setNotice(next.message ?? 'Listo.'); }} />
        </div>
      </div>

      <FormDrawer isOpen={panel === 'lost'} onClose={() => setPanel('')} title={`Marcar como perdido a ${lead.name}`} icon={<ArrowRightLeft size={18} />}>
        <LostForm reasons={options.lost_reasons} busy={busy} error={formError} onSave={(values) => move('lost', values)} />
      </FormDrawer>

      <FormDrawer isOpen={panel === 'task'} onClose={() => setPanel('')} title={editing ? 'Cambiar tarea' : 'Nueva tarea'} subtitle={lead.name} icon={<CalendarPlus size={18} />}>
        <TaskForm key={editing?.id ?? 'new'} owners={options.owners} busy={busy} error={formError} submit={editing ? 'Guardar cambios' : 'Agregar tarea'} initial={editing ? { title: editing.title, day: limaDay(editing.due_at), time: limaTime(editing.due_at), owner_id: editing.owner_id ?? '' } : { title: '', day: addDays(1), time: '10:00', owner_id: lead.owner_id ?? user?.id ?? '' }} onSave={saveTask} />
      </FormDrawer>

      <FormDrawer isOpen={panel === 'demo'} onClose={() => setPanel('')} title="Fijar demostración" subtitle={lead.demo_preferred_text ? `Prefiere: ${lead.demo_preferred_text}` : lead.name} icon={<CalendarClock size={18} />}>
        <form className="space-y-4" data-demo-form onSubmit={(e) => { e.preventDefault(); void update({ demo_at: `${demo.day}T${demo.time}` }, 'Demostración fijada. Quedó como tarea.'); }}>
          <DateTimeFields name="la demostración" day={demo.day} time={demo.time} onDay={(day) => setDemo({ ...demo, day })} onTime={(time) => setDemo({ ...demo, time })} />
          <ErrorAlert message={formError} />
          <SaveButton busy={busy} name="demo" disabled={!demo.day || !demo.time}>Fijar demostración</SaveButton>
        </form>
      </FormDrawer>

      <FormDrawer isOpen={panel === 'proposal'} onClose={() => setPanel('')} title={`Propuesta para ${lead.name}`} subtitle="El importe lo calcula el sistema con los precios de hoy" icon={<FileText size={18} />}>
        <LeadProposalForm lead={lead} plans={options.plans} onCreated={load} />
      </FormDrawer>

      <FormDrawer isOpen={panel === 'edit'} onClose={() => setPanel('')} title={`Editar a ${lead.name}`} icon={<Pencil size={18} />}>
        <form className="space-y-4" data-edit-form onSubmit={saveEdit}>
          <Labeled label="Nombre" htmlFor="edit-name"><input id="edit-name" maxLength={150} {...field('name')} className={inputClass} /></Labeled>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <Labeled label="Celular" htmlFor="edit-phone"><input id="edit-phone" maxLength={30} inputMode="tel" {...field('phone')} className={inputClass} /></Labeled>
            <Labeled label="Correo" htmlFor="edit-email"><input id="edit-email" maxLength={190} {...field('email')} className={inputClass} /></Labeled>
            <Labeled label="Negocio" htmlFor="edit-business"><input id="edit-business" maxLength={200} {...field('business')} className={inputClass} /></Labeled>
            <Labeled label="Rubro"><Select ariaLabel="Rubro" {...field('business_type')} options={options.business_types} placeholder="Sin rubro" /></Labeled>
            <Labeled label="Personas que atienden" htmlFor="edit-team"><input id="edit-team" inputMode="numeric" maxLength={4} {...field('professionals')} className={inputClass} /></Labeled>
            {!lead.paid_at && <Labeled label="Plan que le interesa"><Select ariaLabel="Plan que le interesa" {...field('plan_id')} options={options.plans} placeholder="Aún no sabe" /></Labeled>}
            {!lead.paid_at && <Labeled label="Valor al mes" htmlFor="edit-value"><input id="edit-value" inputMode="decimal" maxLength={10} {...field('monthly_value')} className={inputClass} /></Labeled>}
          </div>
          <ErrorAlert message={formError} />
          <SaveButton busy={busy} name="edit" disabled={form.name.trim().length < 2}>Guardar</SaveButton>
        </form>
      </FormDrawer>
    </div>
  );
}
