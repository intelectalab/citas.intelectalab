'use client';

import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { useEffect, useRef, useState, type KeyboardEvent } from 'react';
import { isNumeric, splitName, type DraftCustomer, type PickedCustomer } from '../finder';
import type { AgendaSchemas } from '@/types/panel';

type Known = AgendaSchemas['CustomerDuplicate'];

interface RegisterInlineProps {
  query: string;
  onBack: () => void;
  onUse: (customer: PickedCustomer) => void;
  onDraft?: (draft: DraftCustomer) => void;
}

export default function RegisterInline({ query, onBack, onUse, onDraft }: RegisterInlineProps) {
  const { user } = useAuth();
  const vocab = useVocabulary();
  const dependents = user?.tenant?.dependents;
  const startsWithNumber = isNumeric(query);
  const [name, setName] = useState(startsWithNumber ? '' : query.trim());
  const [phone, setPhone] = useState(startsWithNumber ? query.trim() : '');
  const [dependent, setDependent] = useState('');
  const [known, setKnown] = useState<Known | null>(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const first = useRef<HTMLInputElement>(null);

  useEffect(() => { first.current?.focus(); }, []);

  const finish = async (samePhone: boolean) => {
    const person = splitName(name);
    if (!person.first_name) return setError('Escribe el nombre.');
    if (phone.replace(/\D/g, '').length < 6) return setError('Escribe el celular.');
    if (dependents?.enabled && dependents.required && !dependent.trim()) return setError(`Escribe el nombre de su ${vocab.dependent.toLowerCase()}.`);

    try {
      setSaving(true);
      setError('');

      if (!samePhone) {
        const res = await api.post<AgendaSchemas['CustomerDuplicates']>('/appointments/customer-duplicates', { phone });
        const match = (res.data?.matches ?? []).find((row) => row.by.includes('celular'));
        if (match) {
          setKnown(match);
          return;
        }
      }

      if (onDraft) {
        onDraft({ ...person, phone: phone.trim(), ...(dependent.trim() ? { dependent_name: dependent.trim() } : {}), ...(samePhone ? { same_phone: true } : {}) });
        return;
      }

      const res = await api.post('/customers', { ...person, phone: phone.trim(), quick: 1, ...(dependent.trim() ? { dependents: [{ name: dependent.trim() }] } : {}) });
      onUse(res.data.customer);
    } catch (err) {
      setError(apiError(err, `No se pudo registrar ${vocab.pick('client', 'al', 'a la')} ${vocab.client.toLowerCase()}.`));
    } finally {
      setSaving(false);
    }
  };

  const onKeyDown = (event: KeyboardEvent) => {
    if (event.key === 'Enter' && event.target instanceof HTMLInputElement) {
      event.preventDefault();
      if (!saving && !known) void finish(false);
    }
    if (event.key === 'Escape') {
      event.preventDefault();
      event.stopPropagation();
      event.nativeEvent.stopImmediatePropagation();
      onBack();
    }
  };

  return (
    <div role="group" aria-label={`Registrar ${vocab.client.toLowerCase()}`} data-register-inline onKeyDown={onKeyDown} className="border border-slate-200 rounded-lg p-3.5 space-y-3 bg-slate-50">
      <p className="text-sm font-semibold text-slate-800">{startsWithNumber ? `Registrar ${vocab.client.toLowerCase()}` : `Registrar a «${query.trim()}»`}</p>
      {startsWithNumber && (
        <div>
          <label className={labelClass} htmlFor="register-name">Nombre y apellido *</label>
          <input ref={first} id="register-name" maxLength={200} autoComplete="off" className={inputClass} value={name} onChange={(e) => setName(e.target.value)} />
        </div>
      )}
      <div>
        <label className={labelClass} htmlFor="register-phone">Celular *</label>
        <input ref={startsWithNumber ? undefined : first} id="register-phone" type="tel" inputMode="tel" maxLength={50} autoComplete="off" placeholder="987 654 321" className={inputClass} value={phone} onChange={(e) => { setPhone(e.target.value); setKnown(null); }} />
      </div>
      {dependents?.enabled && (
        <div>
          <label className={labelClass} htmlFor="register-dependent">{vocab.dependent}{dependents.required ? ' *' : ''}</label>
          <input id="register-dependent" maxLength={150} autoComplete="off" placeholder="Nombre" className={inputClass} value={dependent} onChange={(e) => setDependent(e.target.value)} />
        </div>
      )}
      <ErrorAlert message={error} />
      {known ? (
        <div role="alert" data-phone-taken className="border border-amber-200 bg-amber-50 rounded-lg px-3 py-2.5 space-y-2">
          <p className="text-sm text-amber-800">Ese celular ya es de <strong>{known.name}</strong>.</p>
          <div className="flex flex-wrap gap-2">
            <button type="button" autoFocus data-use-known onClick={() => onUse(known)} className="px-3 py-2 text-sm font-bold rounded-lg bg-brand text-white hover:bg-brand-hover">Usar a {known.first_name}</button>
            <button type="button" disabled={saving} onClick={() => finish(true)} className="px-3 py-2 text-sm font-semibold rounded-lg border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 disabled:opacity-50">Es otra persona</button>
          </div>
        </div>
      ) : (
        <div className="flex flex-wrap justify-end gap-2">
          <button type="button" onClick={onBack} className="px-3 py-2 text-sm font-semibold rounded-lg border border-slate-200 bg-white text-slate-700 hover:bg-slate-50">Volver a buscar</button>
          <button type="button" data-register-continue disabled={saving} onClick={() => finish(false)} className="px-3 py-2 text-sm font-bold rounded-lg bg-brand text-white hover:bg-brand-hover disabled:opacity-50">{saving ? 'Revisando...' : onDraft ? 'Continuar' : 'Registrar'}</button>
        </div>
      )}
    </div>
  );
}
