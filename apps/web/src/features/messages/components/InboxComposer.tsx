'use client';

import { useEffect, useRef, useState, type KeyboardEvent } from 'react';
import { Bot, Clock, Lock, Paperclip, Send } from 'lucide-react';
import { inputClass } from '@/app/components/ui/forms/styles';
import type { InboxSettings } from '../messages';
import { quickMatches } from '../inbox';

export type Draft = { reply: string; note: string; tab: 'reply' | 'note' };

export const EMPTY_DRAFT: Draft = { reply: '', note: '', tab: 'reply' };

interface InboxComposerProps {
  draft: Draft;
  onDraft: (draft: Draft) => void;
  quickReplies: InboxSettings['quick_replies'];
  canReply: boolean;
  canNote: boolean;
  blocked: string | null;
  files: boolean;
  assistant: boolean;
  assistantLabel?: string;
  busy: boolean;
  onReply: () => void;
  onNote: () => void;
  onFile: (file: File | undefined) => void;
  onAssistant: () => void;
}

const CHIPS = 6;

export default function InboxComposer({ draft, onDraft, quickReplies, canReply, canNote, blocked, files, assistant, assistantLabel = 'Que responda la IA', busy, onReply, onNote, onFile, onAssistant }: InboxComposerProps) {
  const area = useRef<HTMLTextAreaElement>(null);
  const picker = useRef<HTMLInputElement>(null);
  const [cursor, setCursor] = useState(0);
  const tab = canReply ? draft.tab : 'note';
  const isNote = tab === 'note';
  const text = isNote ? draft.note : draft.reply;
  const matches = isNote ? [] : quickMatches(text, quickReplies);

  useEffect(() => { setCursor(0); }, [text]);

  const write = (value: string) => onDraft(isNote ? { ...draft, note: value } : { ...draft, reply: value });

  const insert = (body: string) => {
    onDraft({ ...draft, reply: draft.reply.trim() && !draft.reply.startsWith('/') ? `${draft.reply.trimEnd()}\n${body}` : body });
    area.current?.focus();
  };

  const onKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
    if (matches.length > 0) {
      if (event.key === 'ArrowDown') { event.preventDefault(); return setCursor((i) => (i + 1) % matches.length); }
      if (event.key === 'ArrowUp') { event.preventDefault(); return setCursor((i) => (i + matches.length - 1) % matches.length); }
      if (event.key === 'Enter' && !event.shiftKey && !event.ctrlKey && !event.metaKey) { event.preventDefault(); return insert(matches[Math.min(cursor, matches.length - 1)].body); }
      if (event.key === 'Escape') { event.preventDefault(); return write(''); }
    }
    if (event.key === 'Enter' && (event.ctrlKey || event.metaKey) && text.trim() && !busy && (isNote || !blocked)) {
      event.preventDefault();
      if (isNote) onNote();
      else onReply();
    }
  };

  const tabClass = (on: boolean) => `rounded-xl border px-3.5 py-2 text-sm font-semibold transition-colors ${on ? 'border-brand bg-brand text-white' : 'border-slate-200 bg-white text-brand-ink hover:bg-slate-50'}`;

  return (
    <div className={`space-y-2 border-t p-3 sm:p-4 ${isNote ? 'border-amber-200 bg-amber-50' : 'border-slate-200 bg-white'}`} data-composer={tab}>
      <div className="flex flex-wrap items-center gap-2" role="group" aria-label="Qué vas a escribir">
        {canReply && <button type="button" data-tab="reply" aria-pressed={!isNote} onClick={() => onDraft({ ...draft, tab: 'reply' })} className={tabClass(!isNote)}>Responder</button>}
        {canNote && <button type="button" data-tab="note" aria-pressed={isNote} onClick={() => onDraft({ ...draft, tab: 'note' })} className={tabClass(isNote)}>Nota interna</button>}
      </div>

      {!isNote && blocked ? (
        <p className="flex items-start gap-2 text-sm text-slate-600" data-blocked><Clock size={15} className="mt-0.5 shrink-0" aria-hidden="true" /> {blocked}</p>
      ) : (
        <>
          {!isNote && quickReplies.length > 0 && matches.length === 0 && (
            <div className="flex flex-wrap gap-1.5" data-quick-replies>
              {quickReplies.slice(0, CHIPS).map((reply) => (
                <button key={reply.shortcut} type="button" title={reply.body} data-quick={reply.shortcut} onClick={() => insert(reply.body)} className="rounded-full bg-slate-100 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-200">/{reply.shortcut}</button>
              ))}
            </div>
          )}
          {matches.length > 0 && (
            <ul id="quick-options" role="listbox" aria-label="Respuestas rápidas" className="max-h-44 overflow-y-auto rounded-lg border border-slate-200 bg-white">
              {matches.map((reply, index) => (
                <li key={reply.shortcut} id={`quick-${reply.shortcut}`} role="option" aria-selected={index === cursor} onMouseDown={(e) => e.preventDefault()} onClick={() => insert(reply.body)} className={`cursor-pointer px-3 py-2 text-sm ${index === cursor ? 'bg-brand-soft/20' : 'hover:bg-slate-50'}`}>
                  <span className="font-semibold text-brand-ink">/{reply.shortcut}</span> <span className="text-slate-600">{reply.body}</span>
                </li>
              ))}
            </ul>
          )}
          <textarea
            ref={area}
            aria-label={isNote ? 'Nota interna' : 'Respuesta'}
            aria-autocomplete={isNote ? undefined : 'list'}
            aria-controls={matches.length > 0 ? 'quick-options' : undefined}
            aria-activedescendant={matches.length > 0 ? `quick-${matches[Math.min(cursor, matches.length - 1)].shortcut}` : undefined}
            rows={3}
            maxLength={isNote ? 2000 : 4000}
            className={inputClass}
            placeholder={isNote ? 'Escribe algo para tu equipo' : quickReplies.length > 0 ? 'Escribe tu respuesta, o / para usar una respuesta rápida' : 'Escribe tu respuesta'}
            value={text}
            onChange={(e) => write(e.target.value)}
            onKeyDown={onKeyDown}
          />
          {isNote && <p className="flex items-center gap-1.5 text-xs text-amber-800"><Lock size={12} aria-hidden="true" /> Solo la ve tu equipo. Nunca le llega a la otra persona.</p>}
        </>
      )}

      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex flex-wrap gap-2">
          {!isNote && assistant && <button type="button" data-assistant disabled={busy} onClick={onAssistant} className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm font-semibold text-brand-ink hover:bg-slate-50 disabled:opacity-50"><Bot size={15} /> {assistantLabel}</button>}
          {!isNote && files && !blocked && (
            <>
              <input ref={picker} type="file" accept="image/jpeg,image/png,application/pdf" className="hidden" aria-hidden="true" tabIndex={-1} data-wa-file onChange={(e) => { onFile(e.target.files?.[0]); e.target.value = ''; }} />
              <button type="button" data-send-file disabled={busy} onClick={() => picker.current?.click()} className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm font-semibold text-brand-ink hover:bg-slate-50 disabled:opacity-50"><Paperclip size={14} /> Foto o PDF</button>
            </>
          )}
        </div>
        {(isNote || !blocked) && (
          <button type="button" data-send-reply={isNote ? undefined : true} data-save-note={isNote || undefined} disabled={busy || !text.trim()} onClick={isNote ? onNote : onReply} className="ml-auto inline-flex items-center gap-1.5 rounded-xl bg-brand px-4 py-2.5 text-sm font-bold text-white hover:bg-brand-hover disabled:opacity-50">
            {isNote ? <Lock size={14} /> : <Send size={14} />} {busy ? 'Un momento...' : isNote ? 'Guardar nota' : 'Enviar'}
          </button>
        )}
      </div>
    </div>
  );
}
