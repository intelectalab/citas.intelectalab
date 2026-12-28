'use client';

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Bot, CheckCheck, Hand, Lock } from 'lucide-react';
import BackLink from '@/app/components/common/BackLink';
import Badge from '@/app/components/common/Badge';
import Select from '@/app/components/common/Select';
import { ErrorAlert, LoadError, SuccessAlert } from '@/app/components/common/Alert';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import QuickCustomer from '@/features/appointments/components/QuickCustomer';
import { useAppointmentPanels } from '@/features/appointments/components/useAppointmentPanels';
import FormCustomer from '@/features/customers/components/FormCustomer';
import type { PickedCustomer } from '@/features/customers/components/CustomerPicker';
import { momentOf } from '@/features/sales/sales';
import { useAuth } from '@/hooks/useAuth';
import { WA_MESSAGE_BADGES, type ConversationNote, type InboxSettings, type WhatsAppMessage, type WhatsAppThread } from '../messages';
import { contactOf, nameOf, originText, timelineOf } from '../inbox';
import InboxComposer, { EMPTY_DRAFT, type Draft } from './InboxComposer';
import InboxSidePanel from './InboxSidePanel';
import MessageMedia from './MessageMedia';

export type { Draft } from './InboxComposer';

const REFRESH = 15000;
const FILE_TYPES = ['image/jpeg', 'image/png', 'application/pdf'];

interface WhatsAppConversationProps {
  id: string;
  back: string;
  settings: InboxSettings | null;
  draft?: Draft;
  onDraft: (change: (draft: Draft) => Draft) => void;
  onChanged: () => void;
}

function Bubble({ message: m }: { message: WhatsAppMessage }) {
  const out = m.direction === 'out';
  return (
    <div className={`flex ${out ? 'justify-end' : 'justify-start'}`} data-wa-message={m.direction}>
      <div className={`max-w-[85%] rounded-xl px-3.5 py-2.5 text-slate-800 ${out ? 'bg-brand-soft/25' : 'bg-slate-100'}`}>
        {m.template && <span className="mb-0.5 block text-xs font-semibold text-slate-600">Plantilla: {m.template}</span>}
        <p className="whitespace-pre-wrap break-words text-sm">{m.body}</p>
        {m.media && <MessageMedia id={m.id} media={m.media} />}
        <div className="mt-1 flex flex-wrap items-center justify-end gap-1.5 text-xs text-slate-600">
          {m.by_assistant ? <span className="inline-flex items-center gap-1"><Bot size={12} aria-hidden="true" /> Asistente</span> : m.by && <span>{m.by}</span>}
          <span>{m.at ? momentOf(m.at) : ''}</span>
          {out && <Badge tone={WA_MESSAGE_BADGES[m.status]} nowrap data-wa-status={m.status}>{m.status === 'read' ? <span className="inline-flex items-center gap-0.5"><CheckCheck size={11} aria-hidden="true" /> {m.status_label}</span> : m.status_label}</Badge>}
        </div>
        {m.error && <p className="mt-1 text-xs text-rose-700">{m.error}</p>}
      </div>
    </div>
  );
}

export default function WhatsAppConversation({ id, back, settings, draft = EMPTY_DRAFT, onDraft, onChanged }: WhatsAppConversationProps) {
  const { can, hasModule, user } = useAuth();
  const [thread, setThread] = useState<WhatsAppThread | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [missing, setMissing] = useState('');
  const [notice, setNotice] = useState('');
  const [quickOpen, setQuickOpen] = useState(false);
  const [fullOpen, setFullOpen] = useState(false);
  const turn = useRef(0);
  const waiting = useRef(0);
  const scroller = useRef<HTMLDivElement>(null);
  const changed = useRef(onChanged);
  useEffect(() => { changed.current = onChanged; }, [onChanged]);

  const load = useCallback((first = false) => {
    const mine = turn.current;
    waiting.current += 1;
    api.get<WhatsAppThread>(`/whatsapp/conversations/${id}`)
      .then((res) => {
        if (mine !== turn.current) return;
        setThread(res.data);
        setMissing('');
        if (first) changed.current();
      })
      .catch((err) => { if (mine === turn.current) setMissing(apiError(err, 'No se pudo cargar la conversación.')); })
      .finally(() => { waiting.current -= 1; });
  }, [id]);

  useEffect(() => {
    load(true);
    const timer = setInterval(() => { if (!document.hidden && waiting.current === 0) load(); }, REFRESH);
    return () => { turn.current += 1; clearInterval(timer); };
  }, [load]);

  const panels = useAppointmentPanels(() => load());

  const items = useMemo(() => (thread ? timelineOf(thread.messages, thread.notes) : []), [thread]);
  const lastKey = items.at(-1)?.key;
  useEffect(() => {
    if (scroller.current) scroller.current.scrollTop = scroller.current.scrollHeight;
  }, [lastKey]);

  const act = async (action: () => Promise<{ data: WhatsAppThread } | null>, fallback: string, done = ''): Promise<boolean> => {
    turn.current += 1;
    try {
      setBusy(true);
      setError('');
      setNotice('');
      const res = await action();
      if (res) setThread(res.data);
      setNotice(done);
      onChanged();
      return true;
    } catch (err) {
      const data = (err as { response?: { data?: Partial<WhatsAppThread> } }).response?.data;
      if (data?.messages && data.conversation) setThread(data as WhatsAppThread);
      setError(apiError(err, fallback));
      return false;
    } finally {
      turn.current += 1;
      setBusy(false);
    }
  };

  const update = (changes: Record<string, string | null>, fallback: string, done = '') => act(() => api.put<WhatsAppThread>(`/whatsapp/conversations/${id}`, changes), fallback, done);

  const clear = (field: 'reply' | 'note', sent: string) => onDraft((current) => (current[field] === sent ? { ...current, [field]: '' } : current));

  const send = async () => {
    if (await act(() => api.post<WhatsAppThread>(`/whatsapp/conversations/${id}/reply`, { body: draft.reply }), 'No se pudo enviar.')) clear('reply', draft.reply);
  };

  const saveNote = async () => {
    const saved = await act(async () => {
      const res = await api.post<ConversationNote>(`/whatsapp/conversations/${id}/notes`, { body: draft.note });
      setThread((current) => (current ? { ...current, notes: [...current.notes, res.data] } : current));
      return null;
    }, 'No se pudo guardar la nota.', 'Nota guardada. Solo la ve tu equipo.');
    if (saved) clear('note', draft.note);
  };

  const sendFile = async (file: File | undefined) => {
    if (!file) return;
    if (!FILE_TYPES.includes(file.type)) return setError('Se pueden mandar fotos (JPG o PNG) y documentos PDF.');
    if (file.size > 5 * 1024 * 1024) return setError('El archivo pesa demasiado: hasta 5 MB.');
    const form = new FormData();
    form.append('file', file);
    if (draft.reply.trim()) form.append('caption', draft.reply.trim());
    if (await act(() => api.post<WhatsAppThread>(`/whatsapp/conversations/${id}/file`, form), 'No se pudo enviar el archivo.', 'Archivo enviado.')) clear('reply', draft.reply);
  };

  const schedule = async () => {
    const profile = thread?.profile;
    if (!profile) return;
    try {
      setBusy(true);
      setError('');
      const res = await api.get<{ data: PickedCustomer[] }>('/customers', { params: { pick: 1, search: profile.code } });
      const customer = (res.data?.data ?? []).find((row) => row.id === profile.id);
      if (!customer) throw new Error();
      panels.openNew({ customer, origin_label: `Desde la conversación por ${thread.conversation.channel_label}` });
    } catch (err) {
      setError(apiError(err, 'No se pudo abrir la cita. Ábrela desde su ficha.'));
    } finally {
      setBusy(false);
    }
  };

  const link = (customer: { id: string }) => update({ customer_id: customer.id }, 'No se pudo unir la conversación a la ficha.', 'Listo: la conversación quedó unida a su ficha.');

  if (!thread) {
    return (
      <div className="space-y-3 p-4">
        <div className="lg:hidden"><BackLink href={back}>Conversaciones</BackLink></div>
        {missing ? <LoadError message={missing} onRetry={() => load(true)} /> : <p role="status" className="text-sm text-slate-500">Cargando...</p>}
      </div>
    );
  }

  const c = thread.conversation;
  const whatsapp = c.channel === 'whatsapp';
  const email = c.channel === 'email';
  const revoked = whatsapp && thread.consent === 'revoked';
  const origin = originText(c);
  const people = c.assignee && !thread.team.some((person) => person.id === c.assignee!.id) ? [c.assignee, ...thread.team] : thread.team;
  const blocked = revoked
    ? 'No se le puede escribir: pidió no recibir mensajes por WhatsApp.'
    : c.window_open ? null
      : whatsapp
        ? 'Pasaron más de 24 horas desde su último mensaje. WhatsApp solo deja escribirle con una plantilla aprobada; los avisos automáticos salen con la suya.'
        : `Pasaron más de 24 horas desde su último mensaje. ${c.channel_label} no deja responder hasta que vuelva a escribir.`;

  return (
    <div className="min-h-0 lg:overflow-y-auto xl:grid xl:grid-cols-[minmax(0,1fr)_16rem] xl:overflow-hidden" data-whatsapp-conversation={c.id}>
      <div className="flex min-w-0 flex-col xl:min-h-0">
        <div className="space-y-3 border-b border-slate-200 p-4">
          <div className="lg:hidden"><BackLink href={back}>Conversaciones</BackLink></div>
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div className="min-w-0 max-sm:min-w-48 flex-1">
              <h2 className="break-words text-base font-bold text-slate-900">{nameOf(c)}</h2>
              <p className="break-words text-xs text-slate-600">{[c.channel_label, contactOf(c) !== nameOf(c) ? contactOf(c) : '', email ? c.subject ?? '' : ''].filter(Boolean).join(' · ')}</p>
            </div>
            <div className="flex flex-wrap items-center gap-2" data-assignee={c.assigned_to ?? ''}>
              {thread.can.assign ? (
                <div className="w-44"><Select ariaLabel="Responsable" placeholder="Sin responsable" value={c.assigned_to ?? ''} disabled={busy} options={people.map((person) => ({ value: person.id, label: person.name }))} onChange={(e) => update({ assigned_to: String(e.target.value) || null }, 'No se pudo cambiar el responsable.')} /></div>
              ) : c.assignee ? (
                <span className="text-sm text-slate-600">La atiende <strong className="font-semibold text-slate-800">{c.assignee.name}</strong></span>
              ) : thread.can.reply ? (
                <button type="button" data-take disabled={busy} onClick={() => update({ assigned_to: String(user?.id ?? '') }, 'No se pudo tomar la conversación.')} className="rounded-xl border border-slate-200 px-3.5 py-2.5 text-sm font-semibold text-brand-ink hover:bg-slate-50 disabled:opacity-50">Atenderla yo</button>
              ) : <span className="text-sm text-slate-600">Sin responsable</span>}
              {thread.can.reply && <button type="button" data-close-conversation={c.status} disabled={busy} onClick={() => update({ status: c.status === 'closed' ? 'open' : 'closed' }, 'No se pudo cambiar la conversación.')} className="rounded-xl border border-slate-200 px-3.5 py-2.5 text-sm font-semibold text-brand-ink hover:bg-slate-50 disabled:opacity-50">{c.status === 'closed' ? 'Volver a abrir' : 'Cerrar'}</button>}
            </div>
          </div>
          {c.status === 'needs_human' && (
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5" data-handoff>
              <div className="min-w-0 space-y-1">
                <p className="flex items-start gap-2 text-sm text-amber-900"><Hand size={15} className="mt-0.5 shrink-0" aria-hidden="true" /> {c.handoff_reason ?? 'Esta conversación necesita una persona.'}</p>
                {c.handoff_summary && <p className="text-xs text-amber-800" data-handoff-summary>Resumen: {c.handoff_summary}</p>}
              </div>
              {thread.can.reply && <button type="button" data-resolve disabled={busy} onClick={() => act(() => api.post<WhatsAppThread>(`/whatsapp/conversations/${id}/resolve`), 'No se pudo marcar como atendida.', 'Listo: la conversación quedó atendida.')} className="rounded-lg border border-amber-300 bg-white px-3 py-2 text-xs font-bold text-amber-900 hover:bg-amber-100 disabled:opacity-50">Marcar como atendida</button>}
            </div>
          )}
          {whatsapp && thread.consent === 'missing' && <p className="text-xs text-slate-600">No ha aceptado recibir avisos automáticos por WhatsApp. Puedes responderle mientras siga abierta la conversación.</p>}
        </div>

        <div ref={scroller} tabIndex={0} role="region" aria-label="Mensajes" className="max-h-[60dvh] min-h-48 flex-1 space-y-3 overflow-y-auto p-4 xl:max-h-none xl:min-h-0" data-thread>
          {origin && (
            <div className="rounded-xl border border-slate-200 px-3.5 py-2.5" data-origin-card>
              <p className="text-xs text-slate-600">{origin}</p>
              {c.source_detail?.headline && <p className="text-sm font-bold text-slate-900">{c.source_detail.headline}</p>}
            </div>
          )}
          {items.length === 0 && <p className="text-sm text-slate-500">Sin mensajes.</p>}
          {items.map((item) => ('message' in item ? (
            <Bubble key={item.key} message={item.message} />
          ) : item.note.kind === 'event' ? (
            <p key={item.key} data-event className="text-center text-xs text-slate-600">{item.note.body} <span className="whitespace-nowrap">{momentOf(item.note.created_at)}</span></p>
          ) : (
            <div key={item.key} data-note className="ml-auto max-w-[85%] rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5">
              <p className="mb-0.5 flex items-center gap-1 text-xs font-semibold text-amber-900"><Lock size={12} aria-hidden="true" /> Nota interna</p>
              <p className="whitespace-pre-wrap break-words text-sm text-slate-800">{item.note.body}</p>
              <p className="mt-1 text-right text-xs text-slate-600">{item.note.user ? `${item.note.user} · ` : ''}{momentOf(item.note.created_at)}</p>
            </div>
          )))}
          {thread.assistant.length > 0 && (
            <details className="rounded-xl border border-slate-200 px-3.5 py-2.5 text-sm" data-assistant-log>
              <summary className="cursor-pointer font-semibold text-brand-ink">Lo que hizo el asistente</summary>
              <ul className="mt-1.5 space-y-1">{thread.assistant.slice(0, 6).map((log) => <li key={log.id} className="text-xs text-slate-600">{momentOf(log.at)} · <span className="font-semibold">{log.label}</span>{log.reason ? ` · ${log.reason}` : ''}</li>)}</ul>
            </details>
          )}
        </div>

        {(notice || error || missing) && <div className="space-y-2 px-4 pb-3"><SuccessAlert message={notice} /><ErrorAlert message={error || missing} /></div>}

        {(thread.can.reply || thread.can.note) && (
          <InboxComposer
            draft={draft}
            onDraft={(next) => onDraft(() => next)}
            quickReplies={settings?.quick_replies ?? []}
            canReply={thread.can.reply}
            canNote={thread.can.note}
            blocked={blocked}
            files={whatsapp}
            assistant={thread.can.assistant && !email && !c.category?.is_complaint}
            busy={busy}
            onReply={send}
            onNote={saveNote}
            onFile={sendFile}
            onAssistant={() => act(() => api.post<WhatsAppThread>(`/whatsapp/conversations/${id}/assistant`), 'No se pudo pasar la conversación a la IA.', 'Listo: la recepcionista con IA responderá desde el próximo mensaje.')}
          />
        )}
      </div>

      <InboxSidePanel
        thread={thread}
        categories={settings?.categories ?? []}
        busy={busy}
        canLink={thread.can.reply && can('customers.view')}
        canRegister={thread.can.reply && can('customers.create') && can('customers.view')}
        canSchedule={hasModule('agenda') && can('agenda.create')}
        onCategory={(category) => update({ category_id: category }, 'No se pudo cambiar la categoría.')}
        onLink={link}
        onRegister={() => setQuickOpen(true)}
        onSchedule={schedule}
      />

      <QuickCustomer
        isOpen={quickOpen}
        query={[c.contact_name ?? '', c.phone ? c.phone.replace(/^51(?=9\d{8}$)/, '') : '', c.email ?? ''].filter(Boolean).join(' ')}
        onClose={() => setQuickOpen(false)}
        onChosen={(customer) => link(customer)}
        onFullForm={() => { setQuickOpen(false); setFullOpen(true); }}
      />
      <FormCustomer isOpen={fullOpen} onClose={() => setFullOpen(false)} onSubmitSuccess={(created) => { if (created?.id) link(created); }} />
      {panels.panels}
    </div>
  );
}
