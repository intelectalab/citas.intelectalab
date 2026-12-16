'use client';

import { inputClass } from '@/app/components/ui/forms/styles';
import { useEffect, useState, type ReactNode } from 'react';
import { Plus, Search, X } from 'lucide-react';
import { api } from '@/lib/axios';
import { useVocabulary } from '@/hooks/useVocabulary';
import FormCustomer from './FormCustomer';
import Can from '@/app/components/common/Can';

import type { ClientesSchemas } from '@/types/panel';
export type PickedCustomer = ClientesSchemas['PickedCustomer'];

interface CustomerPickerProps {
  value: PickedCustomer | null;
  onChange: (customer: PickedCustomer | null) => void;
  active?: boolean;
  required?: boolean;
  locked?: boolean;
  lockedHint?: string;
  details?: ReactNode;
  onCreate?: (query: string) => void;
}


export default function CustomerPicker({ value, onChange, active = true, required = true, locked = false, lockedHint, details, onCreate }: CustomerPickerProps) {
  const vocab = useVocabulary();
  const [query, setQuery] = useState('');
  const [results, setResults] = useState<PickedCustomer[]>([]);
  const [searching, setSearching] = useState(false);
  const [formOpen, setFormOpen] = useState(false);

  useEffect(() => {
    if (!active) setQuery('');
  }, [active]);

  useEffect(() => {
    if (!active || value || query.trim().length < 2) {
      setResults([]);
      return;
    }

    setSearching(true);
    const timer = setTimeout(() => {
      api.get('/customers', { params: { search: query.trim(), pick: 1 } })
        .then((res) => setResults(res.data?.data ?? []))
        .catch(() => setResults([]))
        .finally(() => setSearching(false));
    }, 300);

    return () => clearTimeout(timer);
  }, [query, value, active]);

  return (
    <div>
      <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">{vocab.client}{required ? ' *' : ''}</label>
      {value ? (
        <div className="flex items-center justify-between gap-3 border border-slate-200 rounded-lg px-3.5 py-2.5 bg-slate-50" data-chosen-customer>
          <div>
            <span className="block text-sm font-semibold text-slate-800">{value.first_name} {value.last_name}</span>
            <span className="block text-xs text-slate-500 font-mono">{value.code}{value.phone ? ` · ${value.phone}` : ''}</span>
            {details}
          </div>
          {locked ? (
            lockedHint && <span className="text-xs text-slate-500 text-right max-w-[50%]">{lockedHint}</span>
          ) : (
            <button
              type="button"
              title={`Cambiar ${vocab.client.toLowerCase()}`}
              onClick={() => { onChange(null); setQuery(''); }}
              className="p-1.5 text-slate-500 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors"
            >
              <X size={16} />
            </button>
          )}
        </div>
      ) : (
        <>
          <div className="flex items-center gap-2">
            <div className="relative flex-1">
              <Search size={15} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-500" />
              <input
                type="text"
                aria-label={`Buscar ${vocab.client.toLowerCase()}`}
                placeholder="Nombre, documento, celular o código"
                className={`${inputClass} pl-9`}
                value={query}
                onChange={(e) => setQuery(e.target.value)}
              />
            </div>
            <Can permission="customers.create" what={`registrar ${vocab.client.toLowerCase()}s`}><button
              type="button"
              data-new-customer
              title={`${vocab.pick('client', 'Nuevo', 'Nueva')} ${vocab.client.toLowerCase()}`}
              aria-label={`${vocab.pick('client', 'Nuevo', 'Nueva')} ${vocab.client.toLowerCase()}`}
              onClick={() => (onCreate ? onCreate(query.trim()) : setFormOpen(true))}
              className="shrink-0 p-2.5 bg-brand text-white rounded-lg hover:bg-brand-hover shadow-sm transition-colors"
            >
              <Plus size={18} className="stroke-[2.5]" />
            </button></Can>
          </div>
          {query.trim().length >= 2 && (
            <div className="mt-1.5 border border-slate-200 rounded-lg divide-y divide-slate-100 max-h-56 overflow-y-auto bg-white">
              {searching && results.length === 0 ? (
                <p className="px-3.5 py-2.5 text-sm text-slate-500">Buscando...</p>
              ) : results.length === 0 ? (
                <p className="px-3.5 py-2.5 text-sm text-slate-500">
                  Sin resultados.
                  {onCreate && (
                    <>
                      {' '}
                      <button type="button" data-register-query onClick={() => onCreate(query.trim())} className="font-semibold text-brand-accent hover:text-brand-ink">
                        Registrar «{query.trim()}»
                      </button>
                    </>
                  )}
                </p>
              ) : (
                results.map((option) => (
                  <button
                    key={option.id}
                    type="button"
                    data-customer={option.id}
                    onClick={() => { onChange(option); setQuery(''); }}
                    className="w-full text-left px-3.5 py-2 hover:bg-slate-50 transition-colors"
                  >
                    <span className="block text-sm font-semibold text-slate-800">{option.first_name} {option.last_name}</span>
                    <span className="block text-xs text-slate-500 font-mono">
                      {option.code}{option.document_number ? ` · ${option.document_number}` : ''}{option.phone ? ` · ${option.phone}` : ''}
                    </span>
                  </button>
                ))
              )}
            </div>
          )}
        </>
      )}

      <FormCustomer
        isOpen={active && formOpen && !onCreate}
        onClose={() => setFormOpen(false)}
        onSubmitSuccess={(created) => {
          if (created?.id) {
            onChange(created);
            setQuery('');
          }
        }}
      />
    </div>
  );
}
