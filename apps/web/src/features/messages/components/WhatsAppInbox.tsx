'use client';

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import Link from 'next/link';
import { useParams, useRouter, useSearchParams } from 'next/navigation';
import { Bot, ChartColumn, Mail, MessageCircle, MessagesSquare, Search, Settings2 } from 'lucide-react';
import BackLink from '@/app/components/common/BackLink';
import Select from '@/app/components/common/Select';
import { LoadError, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass } from '@/app/components/ui/forms/styles';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import { WHATSAPP_BADGES, type InboxSettings, type WhatsAppConversation as Conversation, type WhatsAppInbox as InboxData } from '../messages';
import { INBOX, VIEWS, agoOf, filtersFrom, hasFilters, nameOf, queryOf, type InboxFilters } from '../inbox';
import CategoryTag from './CategoryTag';
import InboxSettingsDrawer from './InboxSettingsDrawer';
import NewEmailDrawer from './NewEmailDrawer';
import { EMPTY_DRAFT } from './InboxComposer';
import WhatsAppConversation, { type Draft } from './WhatsAppConversation';

const REFRESH = 20000;
const headerButton = 'inline-flex items-center gap-1.5 px-3.5 py-2.5 text-sm font-semibold text-brand-ink border border-slate-200 bg-white rounded-xl hover:bg-slate-50 transition-colors';

function Row({ conversation: c, active, query }: { conversation: Conversation; active: boolean; query: string }) {
  return (
    <li>
      <Link
        href={`${INBOX}/${c.id}${query}`}
        scroll={false}
        data-open-conversation={c.id}
        aria-current={active ? 'true' : undefined}
        className={`block border-l-4 px-3 py-3 transition-colors ${active ? 'border-brand bg-brand-soft/20' : 'border-transparent hover:bg-slate-50'}`}
      >
        <span className="flex items-baseline justify-between gap-2">
          <span className={`min-w-0 truncate text-sm text-slate-900 ${c.unread > 0 ? 'font-bold' : 'font-semibold'}`}>{nameOf(c)}</span>
          <span className="shrink-0 text-xs text-slate-500">{agoOf(c.last_message_at)}</span>
        </span>
        <span className="mt-0.5 flex items-center gap-2">
          <span className={`min-w-0 flex-1 truncate text-sm ${c.unread > 0 ? 'font-semibold text-slate-800' : 'text-slate-600'}`}>{c.last ? `${c.last.direction === 'out' ? 'Tú: ' : ''}${c.last.body}` : 'Sin mensajes'}</span>
          {c.unread > 0 && <span className="shrink-0 min-w-5 rounded-full bg-cta px-1.5 text-center text-xs font-bold text-cta-on"><span className="sr-only">Sin leer: </span>{c.unread}</span>}
        </span>
        <span className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1">
          {c.category && <CategoryTag category={c.category} suggested={c.category_suggested} />}
          {c.status === 'needs_human' && <span className="rounded-md bg-amber-50 px-2 py-0.5 text-xs font-semibold text-amber-800" data-conversation-status={c.status}>{c.status_label}</span>}
          <span className="text-xs text-slate-500">{c.channel_label}, {c.assignee?.name ?? 'sin responsable'}</span>
        </span>
      </Link>
    </li>
  );
}

export default function WhatsAppInbox() {
  const router = useRouter();
  const params = useParams<{ id?: string }>();
  const search = useSearchParams();
  const { hasModule } = useAuth();
  const vocab = useVocabulary();
  const selected = params.id ?? null;
  const filters = useMemo(() => filtersFrom(search), [search]);
  const query = queryOf(filters);
  const [data, setData] = useState<InboxData | null>(null);
  const [settings, setSettings] = useState<InboxSettings | null>(null);
  const [term, setTerm] = useState(filters.q);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [more, setMore] = useState(false);
  const [writing, setWriting] = useState(false);
  const [configuring, setConfiguring] = useState(false);
  const [drafts, setDrafts] = useState<Record<string, Draft>>({});
  const pages = useRef(1);
  const turn = useRef(0);
  const typed = useRef(filters.q);
  const waiting = useRef(0);

  const go = useCallback((changes: Partial<InboxFilters>) => {
    const next = queryOf({ ...filtersFrom(new URLSearchParams(window.location.search)), ...changes });
    router.replace(`${INBOX}${selected ? `/${selected}` : ''}${next}`, { scroll: false });
  }, [router, selected]);

  const load = useCallback(async () => {
    const mine = ++turn.current;
    const wanted = filtersFrom(new URLSearchParams(query));
    waiting.current = mine;
    const base = Object.fromEntries(Object.entries(wanted).filter(([, value]) => value));
    try {
      let result: InboxData | null = null;
      for (let page = 0; page < pages.current; page += 1) {
        const cursor: string | null = result?.next_cursor ?? null;
        if (page > 0 && !cursor) break;
        const res: { data: InboxData } = await api.get<InboxData>('/whatsapp/conversations', { params: { ...base, ...(cursor ? { cursor } : {}) } });
        const before: Conversation[] = result?.conversations ?? [];
        const seen = new Set<string>(before.map((c) => c.id));
        result = { ...res.data, conversations: [...before, ...res.data.conversations.filter((c) => !seen.has(c.id))] };
      }
      if (mine === turn.current && result) { setData(result); setError(''); }
    } catch (err) {
      if (mine === turn.current) setError(apiError(err, 'No se pudieron cargar las conversaciones.'));
    } finally {
      if (waiting.current === mine) waiting.current = 0;
    }
  }, [query]);

  useEffect(() => {
    pages.current = 1;
    load();
    const timer = setInterval(() => { if (!document.hidden && !waiting.current) load(); }, REFRESH);
    return () => clearInterval(timer);
  }, [load]);

  useEffect(() => {
    api.get<InboxSettings>('/inbox/settings').then((res) => setSettings(res.data)).catch(() => setSettings(null));
  }, []);

  useEffect(() => {
    if (filters.q === typed.current) return;
    typed.current = filters.q;
    setTerm(filters.q);
  }, [filters.q]);

  useEffect(() => {
    if (term.trim() === filters.q) return;
    const timer = setTimeout(() => { typed.current = term.trim(); go({ q: term.trim() }); }, 350);
    return () => clearTimeout(timer);
  }, [term, filters.q, go]);

  const loadMore = async () => {
    pages.current += 1;
    setMore(true);
    await load();
    setMore(false);
  };

  const rows = data?.conversations ?? null;
  const status = data?.status;
  const email = data?.email;
  const connected = !data || status?.state !== 'none' || data.meta || Boolean(email?.ready);

  return (
    <div className="relative mb-8 space-y-4" data-whatsapp-inbox>
      <div className={selected ? 'hidden lg:block' : undefined}>
        {data?.can.all && <BackLink href="/messages">Mensajes enviados</BackLink>}
        <div className="mt-2 flex flex-wrap items-end justify-between gap-3">
          <div className="min-w-0">
            <h1 className="text-2xl font-bold text-brand-ink">Conversaciones</h1>
            <p className="text-sm text-slate-600">WhatsApp, Instagram, Messenger y correo, con responsable y origen.</p>
          </div>
          <div className="flex flex-wrap gap-2">
            {hasModule('ai_assistant') && data?.can.all && <Link href="/messages/assistant" data-open-assistant className={headerButton}><Bot size={15} /> Recepcionista con IA</Link>}
            {email?.outbound && data?.can.reply && <button type="button" data-action="new-email" onClick={() => setWriting(true)} className={headerButton}><Mail size={15} /> Escribir un correo</button>}
            {data?.can.sources && <Link href="/messages/origen" data-open-sources className={headerButton}><ChartColumn size={15} /> De dónde llegan</Link>}
            {data?.can.edit && <button type="button" data-open-inbox-settings onClick={() => { setNotice(''); setConfiguring(true); }} className={headerButton}><Settings2 size={15} /> Categorías y reparto</button>}
          </div>
        </div>
      </div>

      {status && status.state !== 'ok' && data?.can.settings && (
        <div className={`flex-wrap items-center justify-between gap-3 rounded-2xl border px-4 py-3 ${selected ? 'hidden lg:flex' : 'flex'} ${WHATSAPP_BADGES[status.state]}`} data-whatsapp-state={status.state}>
          <span className="flex items-center gap-2 text-sm font-semibold"><MessageCircle size={16} className="shrink-0" /> WhatsApp de tu empresa: {status.label}</span>
          <Link href="/settings#whatsapp" className="text-xs font-bold underline underline-offset-2">Configurar los canales</Link>
        </div>
      )}

      <SuccessAlert message={notice} />
      <LoadError message={error} onRetry={load} />

      <div className={`space-y-3 ${selected ? 'hidden lg:block' : ''}`}>
        <div className="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1" role="group" aria-label="Qué conversaciones ver">
          {VIEWS.map((view) => {
            const on = filters.view === view.id;
            return (
              <button key={view.id} type="button" data-view={view.id} aria-pressed={on} onClick={() => go({ view: view.id })} className={`shrink-0 whitespace-nowrap rounded-xl border px-3.5 py-2.5 text-sm font-semibold transition-colors ${on ? 'border-brand bg-brand text-white' : 'border-slate-200 bg-white text-brand-ink hover:bg-slate-50'}`}>
                {view.label} {data ? data.counts[view.id] : ''}
              </button>
            );
          })}
        </div>
        <div className="grid grid-cols-2 gap-2 lg:grid-cols-5">
          <div className="relative col-span-2 lg:col-span-1">
            <Search size={15} aria-hidden="true" className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-500" />
            <input type="text" aria-label="Buscar una conversación" placeholder="Nombre o celular" maxLength={80} value={term} onChange={(e) => setTerm(e.target.value)} className={`${inputClass} pl-9`} />
          </div>
          <Select ariaLabel="Categoría" placeholder="Todas las categorías" value={filters.category_id} options={(settings?.categories ?? []).map((c) => ({ value: c.id, label: c.name }))} onChange={(e) => go({ category_id: String(e.target.value) })} />
          <Select ariaLabel="Origen" placeholder="Cualquier origen" value={filters.source} options={settings?.sources ?? []} onChange={(e) => go({ source: String(e.target.value) })} />
          <Select ariaLabel="Canal" placeholder="Todos los canales" value={filters.channel} options={settings?.channels ?? []} onChange={(e) => go({ channel: String(e.target.value) })} />
          <Select ariaLabel="Responsable" placeholder="Todo el equipo" value={filters.assigned_to} options={(settings?.team ?? []).map((p) => ({ value: p.id, label: p.name }))} onChange={(e) => go({ assigned_to: String(e.target.value) })} />
        </div>
      </div>

      <div className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white lg:grid lg:h-[max(42rem,calc(100dvh-19rem))] lg:grid-cols-[17rem_minmax(0,1fr)] xl:grid-cols-[18rem_minmax(0,1fr)]">
        <div className={`min-h-0 border-slate-200 lg:flex lg:flex-col lg:border-r ${selected ? 'hidden' : ''}`}>
          <div className="min-h-0 flex-1 overflow-y-auto" tabIndex={0} role="region" aria-label="Lista de conversaciones">
            {rows && rows.length > 0 && <ul className="divide-y divide-slate-100">{rows.map((c) => <Row key={c.id} conversation={c} active={c.id === selected} query={query} />)}</ul>}
            {!rows && !error && <p className="p-5 text-sm text-slate-500" role="status">Cargando...</p>}
            {rows && rows.length === 0 && (
              <div className="space-y-2 p-5 text-sm text-slate-600" data-empty-inbox>
                <p>{hasFilters(filters) ? 'Ninguna conversación coincide con lo que elegiste.' : filters.view !== 'all' ? 'No hay conversaciones aquí.' : `Aún no hay conversaciones. Aparecen cuando ${vocab.pick('client', 'un', 'una')} ${vocab.client.toLowerCase()} le escribe a tu negocio.`}</p>
                {hasFilters(filters) && <button type="button" onClick={() => { setTerm(''); go({ category_id: '', source: '', assigned_to: '', channel: '', q: '' }); }} className="font-semibold text-brand-accent underline underline-offset-2">Quitar los filtros</button>}
                {!connected && data?.can.settings && <Link href="/settings#whatsapp" className="font-semibold text-brand-accent underline underline-offset-2">Conectar un canal</Link>}
              </div>
            )}
            {data?.next_cursor && <button type="button" data-more disabled={more} onClick={loadMore} className="w-full border-t border-slate-100 px-3 py-3 text-sm font-semibold text-brand-ink hover:bg-slate-50 disabled:opacity-50">{more ? 'Cargando...' : 'Ver más conversaciones'}</button>}
          </div>
        </div>
        {selected ? (
          <WhatsAppConversation
            key={selected}
            id={selected}
            back={`${INBOX}${query}`}
            settings={settings}
            draft={drafts[selected]}
            onDraft={(change) => setDrafts((current) => ({ ...current, [selected]: change(current[selected] ?? EMPTY_DRAFT) }))}
            onChanged={load}
          />
        ) : (
          <div className="hidden place-content-center gap-2 p-8 text-center text-sm text-slate-600 lg:grid">
            <MessagesSquare size={28} aria-hidden="true" className="mx-auto text-slate-500" />
            Elige una conversación para leerla y responder.
          </div>
        )}
      </div>

      <NewEmailDrawer isOpen={writing} onClose={() => setWriting(false)} />
      {settings && (
        <InboxSettingsDrawer
          isOpen={configuring}
          settings={settings}
          onClose={() => setConfiguring(false)}
          onSaved={(saved) => { setSettings(saved); setConfiguring(false); setNotice('Guardado: categorías, respuestas rápidas y reparto.'); load(); }}
        />
      )}
      <p className="sr-only" aria-live="polite">{rows ? `${rows.length} conversaciones a la vista` : ''}</p>
    </div>
  );
}
