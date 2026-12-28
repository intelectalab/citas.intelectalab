'use client';

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Bot, CheckCheck, FileText, Hand, Lock } from 'lucide-react';
import BackLink from '@/app/components/common/BackLink';
import Badge from '@/app/components/common/Badge';
import Select from '@/app/components/common/Select';
import { ErrorAlert, LoadError, SuccessAlert } from '@/app/components/common/Alert';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import InboxComposer, { EMPTY_DRAFT, type Draft } from '@/features/messages/components/InboxComposer';
import { originText, timelineOf } from '@/features/messages/inbox';
import { momentOf } from '@/features/sales/sales';
import { useAuth } from '@/hooks/useAuth';
import { refreshMenuPending } from '@/hooks/useMenuPending';
import type { ConversationNote } from '@/features/messages/messages';
import { MESSAGE_TONES, blockedReason, businessOf, personOf, reachOf, type PlatformInboxOptions, type PlatformInboxSettings, type PlatformMessage, type PlatformSuggestion, type PlatformThread as Thread } from '../platformInbox';
import LeadDrawer from './LeadDrawer';
import PlatformSidePanel from './PlatformSidePanel';
import TemplateDrawer from './TemplateDrawer';

const REFRESH = 10000;
const quiet = 'rounded-xl border border-slate-200 px-3.5 py-2.5 text-sm font-semibold text-brand-ink hover:bg-slate-50 disabled:opacity-50';

interface PlatformThreadProps {
  id: string;
  back: string;
  settings: PlatformInboxSettings | null;
  draft?: Draft;
  onDraft: (change: (draft: Draft) => Draft) => void;
  onChanged: () => void;
}

function Bubble({ message: m }: { message: PlatformMessage }) {
  const out = m.direction === 'out';
  return (
    <div className={`flex ${out ? 'justify-end' : 'justify-start'}`} data-message={m.direction}>
      <div className={`max-w-[85%] rounded-xl px-3.5 py-2.5 text-slate-800 ${out ? 'bg-brand-soft/25' : 'bg-slate-100'}`}>
        {m.template && <span className="mb-0.5 block text-xs font-semibold text-slate-600">Plantilla: {m.template}</span>}
        <p className="whitespace-pre-wrap break-words text-sm">{m.body}</p>
        <div className="mt-1 flex flex-wrap items-center justify-end gap-1.5 text-xs text-slate-600">
          {m.by_assistant ? <span className="inline-flex items-center gap-1"><Bot size={12} aria-hidden="true" /> Asistente</span> : m.by && <span>{m.by}</span>}
          <span>{m.at ? momentOf(m.at) : ''}</span>
          {out && <Badge tone={MESSAGE_TONES[m.status]} nowrap data-message-status={m.status}>{m.status === 'read' ? <span className="inline-flex items-center gap-0.5"><CheckCheck size={11} aria-hidden="true" /> {m.status_label}</span> : m.status_label}</Badge>}
        </div>
        {m.error && <p className="mt-1 text-xs text-rose-700">{m.error}</p>}
      </div>
    </div>
  );
}

export default function PlatformThread({ id, back, settings, draft = EMPTY_DRAFT, onDraft, onChanged }: PlatformThreadProps) {
  const { user } = useAuth();
  const [thread, setThread] = useState<Thread | null>(null);
  const [options, setOptions] = useState<PlatformInboxOptions | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [missing, setMissing] = useState('');
  const [notice, setNotice] = useState('');
  const [proposed, setProposed] = useState('');
  const [panel, setPanel] = useState<'' | 'lead' | 'template'>('');
  const turn = useRef(0);
  const waiting = useRef(0);
  const scroller = useRef<HTMLDivElement>(null);
  const changed = useRef(onChanged);
  useEffect(() => { changed.current = onChanged; }, [onChanged]);

  const load = useCallback((first = false) => {
    const mine = turn.current;
    waiting.current += 1;
    api.get<Thread>(`/admin/inbox/${id}`)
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

  const items = useMemo(() => (thread ? timelineOf(thread.messages, thread.notes) : []), [thread]);
  const lastKey = items.at(-1)?.key;
  useEffect(() => {
    if (scroller.current) scroller.current.scrollTop = scroller.current.scrollHeight;
  }, [lastKey]);

  const act = async <T,>(action: () => Promise<T>, fallback: string, done: string | ((result: T) => string) = ''): Promise<T | null> => {
    turn.current += 1;
    try {
      setBusy(true);
      setError('');
      setNotice('');
      const result = await action();
      setNotice(typeof done === 'string' ? done : done(result));
      onChanged();
      refreshMenuPending();
      return result;
    } catch (err) {
      setError(apiError(err, fallback));
      return null;
    } finally {
      turn.current += 1;
      setBusy(false);
    }
  };

  const take = (request: Promise<{ data: Thread }>) => request.then((res) => { setThread(res.data); return res.data; });
  const update = (changes: Record<string, unknown>, fallback: string, done = '') => act(() => take(api.put<Thread>(`/admin/inbox/${id}`, changes)), fallback, done);

  const reply = async (body: Record<string, unknown>): Promise<boolean> => {
    const sent = await act(() => take(api.post<Thread>(`/admin/inbox/${id}/messages`, body)), 'No se pudo enviar.');
    if (sent && sent.sent === false) setError(sent.message ?? 'No se pudo enviar.');
    return Boolean(sent?.sent);
  };

  const send = async () => {
    const text = draft.reply;
    if (await reply({ body: text })) {
      setProposed('');
      onDraft((current) => (current.reply === text ? { ...current, reply: '' } : current));
    }
  };

  const saveNote = async () => {
    const text = draft.note;
    const saved = await act(() => api.post<ConversationNote>(`/admin/inbox/${id}/notes`, { body: text }).then((res) => {
      setThread((current) => (current ? { ...current, notes: [...current.notes, res.data] } : current));
      return true;
    }), 'No se pudo guardar la nota.', 'Nota guardada. Solo la ve tu equipo.');
    if (saved) onDraft((current) => (current.note === text ? { ...current, note: '' } : current));
  };

  const suggest = async () => {
    const result = await act(() => api.post<PlatformSuggestion>(`/admin/inbox/${id}/suggestion`).then((res) => res.data), 'La IA no pudo proponer una respuesta.');
    if (!result) return;
    if (result.handoff || !result.text) {
      setProposed('');
      setNotice('');
      setError(result.reason ?? 'La IA prefiere que respondas tú.');
      return;
    }
    const text = result.text;
    setProposed(text);
    onDraft((current) => ({ ...current, tab: 'reply', reply: text }));
  };

  const open = async (which: 'lead' | 'template') => {
    if (!options) {
      const loaded = await api.get<PlatformInboxOptions>('/admin/inbox/options').then((res) => res.data).catch((err) => { setError(apiError(err, 'No se pudo abrir.')); return null; });
      if (!loaded) return;
      setOptions(loaded);
    }
    setPanel(which);
  };

  if (!thread) {
    return (
      <div className="space-y-3 p-4">
        <div className="lg:hidden"><BackLink href={back}>Bandeja</BackLink></div>
        {missing ? <LoadError message={missing} onRetry={() => load(true)} /> : <p role="status" className="text-sm text-slate-500">Cargando...</p>}
      </div>
    );
  }

  const c = thread.conversation;
  const team = settings?.team ?? [];
  const people = c.assignee && !team.some((person) => person.id === c.assignee!.id) ? [c.assignee, ...team] : team;
  const origin = originText(c);
  const name = personOf(c);
  const blocked = blockedReason(c);

  return (
    <div className="min-h-0 lg:overflow-y-auto xl:grid xl:grid-cols-[minmax(0,1fr)_16rem] xl:overflow-hidden" data-platform-thread={c.id}>
      <div className="flex min-w-0 flex-col xl:min-h-0">
        <div className="space-y-3 border-b border-slate-200 p-4">
          <div className="lg:hidden"><BackLink href={back}>Bandeja</BackLink></div>
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div className="min-w-48 flex-1">
              <h2 className="break-words text-base font-bold text-slate-900">{[name, businessOf(c)].filter(Boolean).join(' · ')}</h2>
              <p className="break-words text-xs text-slate-600">{[c.channel_label, reachOf(c) !== name ? reachOf(c) : ''].filter(Boolean).join(' · ')}</p>
            </div>
            <div className="flex flex-wrap items-center gap-2" data-assignee={c.assignee?.id ?? ''}>
              {!c.assignee && user?.id && <button type="button" data-take disabled={busy} onClick={() => update({ assigned_to: String(user.id) }, 'No se pudo tomar la conversación.')} className={quiet}>Atenderla yo</button>}
              <div className="w-44"><Select ariaLabel="Responsable" placeholder="Sin responsable" value={c.assignee?.id ?? ''} disabled={busy} options={people.map((person) => ({ value: person.id, label: person.name }))} onChange={(e) => update({ assigned_to: String(e.target.value) || null }, 'No se pudo cambiar el responsable.')} /></div>
              <button type="button" data-close-conversation={c.status} disabled={busy} onClick={() => update({ status: c.status === 'closed' ? 'open' : 'closed' }, 'No se pudo cambiar la conversación.')} className={quiet}>{c.status === 'closed' ? 'Volver a abrir' : 'Cerrar'}</button>
            </div>
          </div>
          {c.status === 'needs_human' && <p className="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-sm text-amber-900" data-handoff><Hand size={15} className="mt-0.5 shrink-0" aria-hidden="true" /> {c.handoff_reason ?? 'Esta conversación necesita una persona.'}</p>}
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
        </div>

        {(notice || error || missing || (proposed && proposed === draft.reply)) && (
          <div className="space-y-2 px-4 pb-3">
            <SuccessAlert message={notice} />
            <ErrorAlert message={error || missing} />
            {proposed && proposed === draft.reply && <p className="flex items-start gap-2 rounded-xl border border-slate-200 px-3 py-2.5 text-sm text-slate-700" role="status" data-proposed><Bot size={15} className="mt-0.5 shrink-0" aria-hidden="true" /> La IA propuso esta respuesta. Léela, cámbiala si hace falta y envíala tú.</p>}
          </div>
        )}

        <InboxComposer
          draft={draft}
          onDraft={(next) => onDraft(() => next)}
          quickReplies={settings?.quick_replies ?? []}
          canReply
          canNote
          blocked={blocked}
          files={false}
          assistant={Boolean(settings?.ai) && !blocked && !c.category?.is_complaint}
          assistantLabel="Que la IA proponga"
          busy={busy}
          onReply={send}
          onNote={saveNote}
          onFile={() => undefined}
          onAssistant={suggest}
        />
        {c.channel === 'whatsapp' && !c.window_open && draft.tab === 'reply' && (
          <div className="border-t border-slate-100 px-4 py-3">
            <button type="button" data-open-template disabled={busy} onClick={() => open('template')} className={`inline-flex items-center gap-1.5 ${quiet}`}><FileText size={15} /> Enviar una plantilla</button>
          </div>
        )}
      </div>

      <PlatformSidePanel
        conversation={c}
        categories={settings?.categories ?? []}
        busy={busy}
        onCategory={(category) => update({ category }, 'No se pudo cambiar la categoría.')}
        onAi={(ai_enabled) => update({ ai_enabled }, 'No se pudo cambiar.')}
        onLink={(match) => update(match.kind === 'lead' ? { lead_id: match.id } : { tenant_ref: match.id }, 'No se pudo unir la conversación.', 'Listo: la conversación quedó unida a su ficha.')}
        onLead={() => open('lead')}
        aiOn={Boolean(settings?.ai)}
      />

      {options && panel === 'lead' && (
        <LeadDrawer conversation={c} types={options.business_types} onClose={() => setPanel('')} onSaved={(saved) => { setThread(saved); setPanel(''); setError(''); setNotice('Listo: ya está en Interesados.'); onChanged(); }} />
      )}
      {options && panel === 'template' && (
        <TemplateDrawer options={options} name={name} busy={busy} onClose={() => setPanel('')} onSend={async (template) => { const sent = await reply({ template }); setPanel(''); return sent; }} />
      )}
    </div>
  );
}
