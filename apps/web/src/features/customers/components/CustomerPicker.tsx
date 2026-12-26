'use client';

import { inputClass } from '@/app/components/ui/forms/styles';
import { useEffect, useId, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { Plus, Search, UserPlus } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import FormCustomer from './FormCustomer';
import RegisterInline from './RegisterInline';
import Can from '@/app/components/common/Can';
import { highlightParts, initialsOf, searchable, visitAgo, type DraftCustomer, type PickedCustomer } from '../finder';

export type { DraftCustomer, PickedCustomer } from '../finder';

interface CustomerPickerProps {
  value: PickedCustomer | null;
  onChange: (customer: PickedCustomer | null) => void;
  active?: boolean;
  required?: boolean;
  locked?: boolean;
  lockedHint?: string;
  details?: ReactNode;
  onCreate?: (query: string) => void;
  focusOnOpen?: boolean;
  draft?: DraftCustomer | null;
  onDraft?: (draft: DraftCustomer | null) => void;
}

const SEARCH_WAIT = 200;

function Marked({ text, query }: { text: string; query: string }) {
  return <>{highlightParts(text, query).map((part, index) => (part.hit ? <mark key={index} className="bg-brand-soft/40 text-inherit rounded-sm">{part.text}</mark> : <span key={index}>{part.text}</span>))}</>;
}

function Initials({ first, last }: { first?: string | null; last?: string | null }) {
  return <span aria-hidden="true" className="w-9 h-9 shrink-0 rounded-full bg-brand-soft/25 text-brand-ink text-xs font-bold flex items-center justify-center">{initialsOf(first, last)}</span>;
}

export default function CustomerPicker({ value, onChange, active = true, required = true, locked = false, lockedHint, details, onCreate, focusOnOpen = false, draft = null, onDraft }: CustomerPickerProps) {
  const vocab = useVocabulary();
  const { can, user } = useAuth();
  const id = useId();
  const [query, setQuery] = useState('');
  const [results, setResults] = useState<PickedCustomer[]>([]);
  const [shownFor, setShownFor] = useState<string | null>(null);
  const [failed, setFailed] = useState(false);
  const [open, setOpen] = useState(false);
  const [cursor, setCursor] = useState(-1);
  const [registering, setRegistering] = useState<string | null>(null);
  const [formOpen, setFormOpen] = useState(false);
  const input = useRef<HTMLInputElement>(null);
  const box = useRef<HTMLDivElement>(null);
  const refocus = useRef(false);
  const changeButton = useRef<HTMLButtonElement>(null);
  const justChosen = useRef(false);

  const chosen = Boolean(value || draft);
  const client = vocab.client.toLowerCase();
  const term = searchable(query) ? query.trim() : '';
  const listOpen = open && !chosen && registering === null;
  const waiting = shownFor !== term;
  const canRegister = can('customers.create') && term !== '';
  const refining = waiting && term !== '' && Boolean(shownFor);
  const rows = waiting && !refining ? [] : results;
  const registerAt = canRegister && !waiting ? rows.length : -1;
  const total = rows.length + (registerAt >= 0 ? 1 : 0);

  useEffect(() => {
    if (active) return;
    setQuery('');
    setOpen(false);
    setRegistering(null);
    setResults([]);
    setShownFor(null);
  }, [active]);

  useEffect(() => {
    if (!active || chosen || registering !== null) return;
    if (!focusOnOpen && !refocus.current) return;
    refocus.current = false;
    const timer = setTimeout(() => { input.current?.focus({ preventScroll: true }); setOpen(true); }, 60);
    return () => clearTimeout(timer);
  }, [active, chosen, registering, focusOnOpen]);

  useEffect(() => {
    if (!chosen || !justChosen.current) return;
    justChosen.current = false;
    changeButton.current?.focus({ preventScroll: true });
  }, [chosen]);

  useEffect(() => {
    if (!active || !listOpen) return;
    let alive = true;
    const timer = setTimeout(() => {
      api.get<{ data: PickedCustomer[] }>('/customers', { params: { pick: 1, ...(term ? { search: term } : {}) } })
        .then((res) => { if (alive) { setResults(res.data?.data ?? []); setFailed(false); } })
        .catch(() => { if (alive) { setResults([]); setFailed(true); } })
        .finally(() => { if (alive) { setShownFor(term); setCursor(term ? 0 : -1); } });
    }, term ? SEARCH_WAIT : 0);

    return () => { alive = false; clearTimeout(timer); };
  }, [term, active, listOpen]);

  useEffect(() => {
    if (!listOpen) return;
    const outside = (event: MouseEvent) => { if (!box.current?.contains(event.target as Node)) setOpen(false); };
    document.addEventListener('mousedown', outside);
    return () => document.removeEventListener('mousedown', outside);
  }, [listOpen]);

  useEffect(() => {
    if (cursor >= 0) document.getElementById(`${id}-${cursor}`)?.scrollIntoView?.({ block: 'nearest' });
  }, [cursor, id]);

  const choose = (customer: PickedCustomer) => {
    justChosen.current = true;
    setQuery('');
    setOpen(false);
    setRegistering(null);
    onDraft?.(null);
    onChange(customer);
  };

  const clear = () => {
    refocus.current = true;
    setQuery('');
    onDraft?.(null);
    onChange(null);
  };

  const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      if (!listOpen) return setOpen(true);
      if (total === 0) return;
      setCursor((current) => (event.key === 'ArrowDown' ? (current + 1) % total : (current <= 0 ? total : current) - 1));
    } else if (event.key === 'Enter') {
      event.preventDefault();
      if (!listOpen || waiting || cursor < 0) return;
      if (cursor === registerAt) setRegistering(query.trim());
      else if (rows[cursor]) choose(rows[cursor]);
    } else if (event.key === 'Escape' && (query || (listOpen && !focusOnOpen))) {
      event.preventDefault();
      event.stopPropagation();
      event.nativeEvent.stopImmediatePropagation();
      if (query) setQuery('');
      else setOpen(false);
    } else if (event.key === 'Tab') {
      setOpen(false);
    }
  };

  const rowClass = (index: number) => `w-full flex items-center gap-3 text-left px-3.5 py-2 min-h-[52px] cursor-pointer transition-colors ${cursor === index ? 'bg-brand-soft/20' : 'hover:bg-slate-50'}`;

  return (
    <div ref={box}>
      <label htmlFor={chosen || registering !== null ? undefined : `${id}-input`} className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">{vocab.client}{required ? ' *' : ''}</label>
      {value || draft ? (
        <div className="flex items-center justify-between gap-3 border border-slate-200 rounded-lg px-3.5 py-2.5 bg-slate-50" data-chosen-customer>
          <div className="flex items-start gap-3 min-w-0">
            <Initials first={(value ?? draft)!.first_name} last={(value ?? draft)!.last_name} />
            <div className="min-w-0">
              <span className="block text-sm font-semibold text-slate-800">{(value ?? draft)!.first_name} {(value ?? draft)!.last_name}</span>
              {value ? (
                <>
                  <span className="block text-xs text-slate-500 font-mono">{value.code}{value.phone ? ` · ${value.phone}` : ''}</span>
                  {value.last_visit_at && <span className="block text-xs text-slate-500 first-letter:uppercase">{visitAgo(value.last_visit_at)}</span>}
                </>
              ) : (
                <>
                  <span className="block text-xs text-slate-500 font-mono">{draft!.phone}{draft!.dependent_name ? ` · ${draft!.dependent_name}` : ''}</span>
                  <span className="block text-xs text-slate-500" data-draft-note>Se registra al agendar.</span>
                </>
              )}
              {details}
            </div>
          </div>
          {locked ? (
            lockedHint && <span className="text-xs text-slate-500 text-right max-w-[50%]">{lockedHint}</span>
          ) : (
            <button ref={changeButton} type="button" title={`Cambiar ${client}`} onClick={clear} className="shrink-0 px-2.5 py-1.5 text-xs font-bold text-brand-ink border border-slate-200 bg-white hover:bg-slate-50 rounded-lg transition-colors">
              Cambiar
            </button>
          )}
        </div>
      ) : registering !== null ? (
        <RegisterInline
          query={registering}
          onBack={() => { refocus.current = true; setRegistering(null); }}
          onUse={choose}
          onDraft={onDraft ? (next) => { justChosen.current = true; setRegistering(null); setQuery(''); setOpen(false); onDraft(next); } : undefined}
        />
      ) : (
        <>
          <div className="flex items-center gap-2">
            <div className="relative flex-1">
              <Search size={15} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-500" />
              <input
                ref={input}
                id={`${id}-input`}
                type="text"
                role="combobox"
                aria-label={`Buscar ${client}`}
                aria-expanded={listOpen}
                aria-controls={`${id}-list`}
                aria-autocomplete="list"
                aria-activedescendant={listOpen && cursor >= 0 && cursor < total ? `${id}-${cursor}` : undefined}
                autoComplete="off"
                placeholder={user?.tenant?.dependents?.enabled ? `Nombre, celular, documento o ${vocab.dependent.toLowerCase()}` : 'Nombre, celular o documento'}
                className={`${inputClass} pl-9`}
                value={query}
                onFocus={() => setOpen(true)}
                onClick={() => setOpen(true)}
                onChange={(e) => { setQuery(e.target.value); setOpen(true); }}
                onKeyDown={onKeyDown}
              />
            </div>
            <Can permission="customers.create" what={`registrar ${client}s`}><button
              type="button"
              data-new-customer
              title={`${vocab.pick('client', 'Nuevo', 'Nueva')} ${client}`}
              aria-label={`${vocab.pick('client', 'Nuevo', 'Nueva')} ${client}`}
              onClick={() => (onCreate ? onCreate(query.trim()) : setFormOpen(true))}
              className="shrink-0 p-2.5 bg-brand text-white rounded-lg hover:bg-brand-hover shadow-sm transition-colors"
            >
              <Plus size={18} className="stroke-[2.5]" />
            </button></Can>
          </div>
          {listOpen && (
            <div className="mt-1.5 border border-slate-200 rounded-lg max-h-80 overflow-y-auto bg-white" data-customer-list={term ? 'search' : 'recent'}>
              {!term && rows.length > 0 && !waiting && <p className="px-3.5 pt-2.5 pb-1 text-[11px] font-bold uppercase tracking-wider text-slate-500">Últimos atendidos</p>}
              <div id={`${id}-list`} role="listbox" aria-label={term ? vocab.clients : 'Últimos atendidos'} className={`divide-y divide-slate-100 ${refining ? 'opacity-60' : ''}`}>
                {rows.map((option, index) => {
                  const pets = (option.dependents ?? []).map((d) => d.name).join(', ');
                  return (
                    <div
                      key={option.id}
                      id={`${id}-${index}`}
                      role="option"
                      aria-selected={cursor === index}
                      data-customer={option.id}
                      onMouseDown={(e) => e.preventDefault()}
                      onClick={() => choose(option)}
                      className={rowClass(index)}
                    >
                      <Initials first={option.first_name} last={option.last_name} />
                      <span className="min-w-0 flex-1">
                        <span className="block text-sm font-semibold text-slate-800 truncate"><Marked text={`${option.first_name} ${option.last_name}`.trim()} query={term} />{pets && <span className="font-normal text-slate-600"> · <Marked text={pets} query={term} /></span>}</span>
                        <span className="block text-xs text-slate-500 truncate">
                          {option.phone && <Marked text={option.phone} query={term} />}
                          {[option.last_visit_at ? visitAgo(option.last_visit_at) : ''].filter(Boolean).map((text) => `${option.phone ? ' · ' : ''}${text}`)}
                          {!option.phone && !option.last_visit_at && option.code}
                        </span>
                      </span>
                      {option.group && <span className="shrink-0 max-w-[35%] truncate px-2 py-0.5 rounded-full bg-brand-soft/25 text-brand-ink text-[11px] font-bold">{option.group.label}</span>}
                    </div>
                  );
                })}
                {registerAt >= 0 && (
                  <div
                    id={`${id}-${registerAt}`}
                    role="option"
                    aria-selected={cursor === registerAt}
                    data-register-query
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={() => setRegistering(query.trim())}
                    className={`${rowClass(registerAt)} text-sm font-semibold text-brand-ink`}
                  >
                    <span className="w-9 h-9 shrink-0 rounded-full border border-dashed border-brand-accent flex items-center justify-center"><UserPlus size={16} aria-hidden="true" /></span>
                    Registrar a «{query.trim()}»
                  </div>
                )}
              </div>
              <p role="status" className={rows.length === 0 || failed ? 'px-3.5 py-2.5 text-sm text-slate-500' : 'sr-only'}>
                {waiting ? (rows.length === 0 ? 'Buscando...' : '') : failed ? 'No se pudo buscar. Escribe otra vez para intentarlo.' : rows.length === 0 ? (term ? 'Nadie con esos datos.' : 'Escribe un nombre o un celular.') : `${rows.length} ${rows.length === 1 ? 'resultado' : 'resultados'}`}
              </p>
            </div>
          )}
        </>
      )}

      <FormCustomer
        isOpen={active && formOpen && !onCreate}
        onClose={() => setFormOpen(false)}
        onSubmitSuccess={(created) => { if (created?.id) choose(created); }}
      />
    </div>
  );
}
