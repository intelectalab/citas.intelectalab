'use client';

import { useState } from 'react';
import { ArrowRightLeft, CalendarCheck, FileText, Mail, MessageCircle, MessagesSquare, Phone, StickyNote } from 'lucide-react';
import { api } from '@/lib/axios';
import type { SitioSchemas } from '@/types/panel';
import Select from '@/app/components/common/Select';
import SectionTitle from '@/app/components/common/SectionTitle';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import { card, fillText, waLink, when, type Lead, type LeadDetailData, type LeadEvent } from '../leads';
import { Labeled, SaveButton, ghost } from './ui';

export type Writing = SitioSchemas['LeadWriting'];
export type WriteKind = 'note' | 'whatsapp' | 'email' | 'call';

const KINDS: { id: WriteKind; label: string; icon: typeof Phone }[] = [
  { id: 'note', label: 'Nota', icon: StickyNote },
  { id: 'whatsapp', label: 'WhatsApp', icon: MessageCircle },
  { id: 'email', label: 'Correo', icon: Mail },
  { id: 'call', label: 'Llamada', icon: Phone },
];

const EVENT: Record<LeadEvent['kind'], { icon: typeof Phone; tone: string }> = {
  stage: { icon: ArrowRightLeft, tone: 'bg-brand-soft/20 text-brand-accent' },
  note: { icon: StickyNote, tone: 'bg-amber-50 text-amber-700' },
  chat: { icon: MessagesSquare, tone: 'bg-sky-50 text-sky-700' },
  call: { icon: Phone, tone: 'bg-violet-50 text-violet-700' },
  email: { icon: Mail, tone: 'bg-sky-50 text-sky-700' },
  whatsapp: { icon: MessageCircle, tone: 'bg-emerald-50 text-emerald-700' },
  task: { icon: CalendarCheck, tone: 'bg-slate-100 text-slate-600' },
  proposal: { icon: FileText, tone: 'bg-orange-50 text-orange-800' },
};

const eventTitle = (event: LeadEvent) => {
  if (event.kind === 'stage') return event.from_label ? `De ${event.from_label} a ${event.to_label}` : `Llegó como ${event.to_label}`;
  if (event.kind === 'call') return event.answered ? 'Llamada contestada' : 'Llamada sin respuesta';
  if (event.kind === 'whatsapp') return event.incoming ? 'Escribió por WhatsApp' : 'WhatsApp enviado';
  return { note: 'Nota', chat: 'Conversación en el chat del sitio', email: event.incoming ? 'Escribió por correo' : 'Correo enviado', task: 'Tarea', proposal: 'Propuesta' }[event.kind];
};

interface Props {
  lead: Lead;
  events: LeadEvent[];
  nextCursor: string | null;
  writing: Writing;
  kind: WriteKind;
  onKind: (kind: WriteKind) => void;
  onSaved: (data: LeadDetailData) => void;
}

export default function LeadActivity({ lead, events, nextCursor, writing, kind, onKind, onSaved }: Props) {
  const [body, setBody] = useState('');
  const [subject, setSubject] = useState('');
  const [answered, setAnswered] = useState(true);
  const [template, setTemplate] = useState('');
  const [params, setParams] = useState<string[]>([]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [older, setOlder] = useState<{ base: string | null; items: LeadEvent[]; cursor: string | null } | null>(null);

  const extra = older && older.base === nextCursor ? older : null;
  const cursor = extra ? extra.cursor : nextCursor;
  const shown = extra ? [...events, ...extra.items] : events;
  const direct = writing.whatsapp && writing.window;
  const chosen = writing.templates.find((item) => `${item.name}|${item.language}` === template);

  const send = async (payload: Record<string, unknown>) => {
    try {
      setBusy(true);
      setError('');
      const res = await api.post<LeadDetailData>(`/admin/web/leads/${lead.id}/activity`, { kind, ...payload });
      setBody('');
      setSubject('');
      setTemplate('');
      setParams([]);
      onSaved(res.data);
    } catch (err) {
      setError(apiError(err, kind === 'note' ? 'No se pudo guardar la nota.' : 'No se pudo completar. Inténtalo de nuevo.'));
    } finally { setBusy(false); }
  };

  const submit = (event: React.FormEvent) => {
    event.preventDefault();
    if (kind === 'call') return send({ body, answered });
    if (kind === 'email') return send({ body, subject });
    if (kind === 'whatsapp' && !direct) return send({ template: { name: chosen?.name, language: chosen?.language, params } });
    return send({ body });
  };

  const more = async () => {
    try {
      const res = await api.get<SitioSchemas['LeadActivityList']>(`/admin/web/leads/${lead.id}/activity`, { params: { cursor } });
      setOlder({ base: nextCursor, items: [...(extra?.items ?? []), ...res.data.items], cursor: res.data.next_cursor });
    } catch (err) { setError(apiError(err, 'No se pudo cargar el resto.')); }
  };

  const missing = kind === 'whatsapp' ? (lead.phone ? '' : 'No tiene celular anotado.') : kind === 'email' ? (!lead.email ? 'No tiene correo anotado.' : writing.email ? '' : 'El correo de la plataforma aún no está configurado.') : '';
  const texts = (kind === 'whatsapp' || kind === 'email') && writing.texts.length > 0 && !missing;

  return (
    <section className={`${card} p-4 sm:p-5 space-y-4`} data-lead-activity>
      <SectionTitle>Actividad</SectionTitle>
      <div className="grid grid-cols-2 min-[480px]:grid-cols-4 gap-2" role="group" aria-label="Qué quieres hacer">
        {KINDS.map(({ id, label, icon: Icon }) => <button key={id} type="button" data-write={id} aria-pressed={kind === id} onClick={() => { onKind(id); setError(''); }} className={`inline-flex items-center justify-center gap-1.5 px-2 py-2 text-xs font-bold rounded-lg border cursor-pointer ${kind === id ? 'bg-brand text-white border-brand' : 'bg-white text-brand-ink border-slate-200 hover:bg-slate-50'}`}><Icon size={14} /> {label}</button>)}
      </div>

      {missing ? <p className="text-sm text-slate-600">{missing}</p> : (
        <form className="space-y-3" data-activity-form onSubmit={submit}>
          {texts && <Select ariaLabel="Usar un texto guardado" value="" clearable={false} onChange={(e) => { const found = writing.texts.find((t) => t.name === e.target.value); if (found) setBody(fillText(found.body, lead, writing.product)); }} options={writing.texts.map((t) => ({ value: t.name, label: t.name }))} placeholder="Usar un texto guardado" />}
          {kind === 'call' && <div className="flex items-center justify-between gap-3 text-sm font-semibold text-slate-700"><span>{answered ? 'Contestó' : 'No contestó'}</span><Switch label="Contestó la llamada" checked={answered} onChange={setAnswered} /></div>}
          {kind === 'email' && <Labeled label="Asunto" htmlFor="activity-subject"><input id="activity-subject" maxLength={150} value={subject} onChange={(e) => setSubject(e.target.value)} className={inputClass} /></Labeled>}
          <Labeled label={{ note: 'Nota', whatsapp: 'Mensaje', email: 'Mensaje', call: 'Qué hablaron (opcional)' }[kind]} htmlFor="activity-body"><textarea id="activity-body" rows={3} maxLength={2000} value={body} onChange={(e) => setBody(e.target.value)} className={inputClass} /></Labeled>
          {kind !== 'whatsapp' && <SaveButton busy={busy} name="activity" disabled={kind !== 'call' && body.trim().length < 2}>{{ note: 'Guardar nota', email: 'Enviar correo', call: 'Anotar llamada' }[kind]}</SaveButton>}
          {kind === 'whatsapp' && direct && <SaveButton busy={busy} name="activity" disabled={body.trim().length < 2}>Enviar WhatsApp</SaveButton>}
          {kind === 'whatsapp' && !direct && (
            <div className="space-y-3" data-whatsapp-closed>
              <p className="text-xs text-slate-600">{writing.whatsapp ? 'No escribió en las últimas 24 horas: WhatsApp solo permite enviarle una plantilla aprobada. También puedes escribirle desde tu propio WhatsApp.' : 'El WhatsApp de la plataforma no está conectado. Escríbele desde tu propio WhatsApp y déjalo anotado.'}</p>
              <div className="flex flex-wrap gap-2">
                <a href={waLink(lead.phone ?? '', body)} target="_blank" rel="noopener noreferrer" className={ghost}><MessageCircle size={14} /> Abrir mi WhatsApp</a>
                <button type="button" data-log-whatsapp disabled={busy || body.trim().length < 2} onClick={() => send({ body, manual: true })} className={ghost}>Ya le escribí: anotarlo</button>
              </div>
              {writing.whatsapp && writing.templates.length > 0 && (
                <div className="space-y-3 pt-3 border-t border-slate-100">
                  <Select ariaLabel="Plantilla aprobada" value={template} onChange={(e) => { const value = String(e.target.value); setTemplate(value); const found = writing.templates.find((item) => `${item.name}|${item.language}` === value); setParams(Array.from({ length: found?.params ?? 0 }, (_, i) => (i === 0 ? lead.name.split(' ')[0] : ''))); }} options={writing.templates.map((item) => ({ value: `${item.name}|${item.language}`, label: item.name }))} placeholder="Elige una plantilla aprobada" />
                  {chosen && <p className="text-sm text-slate-600 whitespace-pre-line rounded-lg bg-slate-50 p-3">{chosen.body}</p>}
                  {params.map((value, index) => <input key={index} aria-label={`Dato ${index + 1} de la plantilla`} placeholder={`Dato ${index + 1}`} maxLength={300} value={value} onChange={(e) => setParams(params.map((old, i) => (i === index ? e.target.value : old)))} className={inputClass} />)}
                  {chosen && <SaveButton busy={busy} name="activity" disabled={params.some((value) => !value.trim())}>Enviar plantilla</SaveButton>}
                </div>
              )}
            </div>
          )}
        </form>
      )}
      <ErrorAlert message={error} />

      <ol className="space-y-3 pt-4 border-t border-slate-100" data-lead-events>
        {shown.map((event) => {
          const { icon: Icon, tone } = EVENT[event.kind] ?? EVENT.note;
          return (
            <li key={event.id} className="flex gap-3">
              <span className={`mt-0.5 w-7 h-7 rounded-full shrink-0 flex items-center justify-center ${tone}`}><Icon size={14} /></span>
              <span className="min-w-0 text-sm">
                <span className="block font-semibold text-slate-800">{eventTitle(event)}</span>
                {event.body && <span className="block text-slate-600 whitespace-pre-line break-words">{event.body}</span>}
                <span className="block text-xs text-slate-500">{when(event.at)} · {event.user_name ?? (event.incoming ? lead.name : 'automático')}</span>
              </span>
            </li>
          );
        })}
      </ol>
      {cursor && <button type="button" onClick={more} className="text-xs font-bold text-brand-accent hover:text-brand-ink cursor-pointer">Ver más</button>}
    </section>
  );
}
