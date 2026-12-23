'use client';

import { useEffect, useState } from 'react';
import { CalendarPlus, Loader2, PawPrint, Pencil } from 'lucide-react';
import { api } from '@/lib/axios';
import LoadFailed from '@/app/components/common/LoadFailed';
import type { BookingPreset } from './BookingFlow';
import DateField from '@/app/components/common/DateField';
import { formatDate, todayISO } from '@/features/appointments/appointments';
import { portalError } from '../portal';

import type { PortalSchemas } from '@/types/panel';

type DependentRow = PortalSchemas['PortalDependentRow'];

const ageOf = (birth: string | null) => {
  if (!birth) return null;
  const born = new Date(`${birth}T12:00:00`);
  const now = new Date();
  let months = (now.getFullYear() - born.getFullYear()) * 12 + now.getMonth() - born.getMonth();
  if (now.getDate() < born.getDate()) months -= 1;
  if (months < 0) return null;
  if (months < 12) return months === 1 ? '1 mes' : `${months} meses`;
  const years = Math.floor(months / 12);
  return years === 1 ? '1 año' : `${years} años`;
};

const field = 'w-full text-sm border border-slate-200 rounded-xl px-3 py-2 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand';

function EditDependent({ item, onSaved, onCancel }: { item: DependentRow; onSaved: (row: DependentRow) => void; onCancel: () => void }) {
  const [name, setName] = useState(item.name);
  const [species, setSpecies] = useState(item.species ?? '');
  const [breed, setBreed] = useState(item.breed ?? '');
  const [birth, setBirth] = useState(item.birth_date ?? '');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  const save = async () => {
    if (!name.trim()) return setError('Escribe el nombre.');
    try {
      setSaving(true);
      setError('');
      const res = await api.put<PortalSchemas['PortalDependent']>(`/portal/dependents/${item.id}`, { name: name.trim(), species: species.trim() || null, breed: breed.trim() || null, birth_date: birth || null });
      onSaved({ ...item, name: res.data.name, species: res.data.species, breed: res.data.breed, birth_date: res.data.birth_date ?? null });
    } catch (err) {
      setError(portalError(err, 'No se pudieron guardar los cambios.'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="space-y-2" data-dependent-form={item.id}>
      <input aria-label="Nombre" placeholder="Nombre" maxLength={150} value={name} onChange={(e) => setName(e.target.value)} className={field} />
      <div className="grid grid-cols-2 gap-2">
        <input aria-label="Especie o tipo" placeholder="Especie o tipo" maxLength={80} value={species} onChange={(e) => setSpecies(e.target.value)} className={field} />
        <input aria-label="Raza" placeholder="Raza" maxLength={80} value={breed} onChange={(e) => setBreed(e.target.value)} className={field} />
      </div>
      <DateField value={birth} onChange={setBirth} ariaLabel="Fecha de nacimiento" max={todayISO()} min="1900-01-01" clearable />
      {error && <p role="alert" className="text-xs text-red-600">{error}</p>}
      <div className="flex gap-2">
        <button type="button" data-action="save-dependent" disabled={saving} onClick={save} className="px-3 py-1.5 text-xs font-bold bg-brand text-white rounded-lg hover:bg-brand-hover disabled:opacity-50">{saving ? 'Guardando...' : 'Guardar'}</button>
        <button type="button" onClick={onCancel} className="px-3 py-1.5 text-xs font-semibold border border-slate-200 bg-white text-slate-600 rounded-lg hover:bg-slate-50">Cancelar</button>
      </div>
    </div>
  );
}

export default function PortalDependents({ canBook, onBook }: { canBook: boolean; onBook: (preset: BookingPreset) => void }) {
  const [items, setItems] = useState<DependentRow[] | null>(null);
  const [editingId, setEditingId] = useState<string | null>(null);
  const [failed, setFailed] = useState(false);
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    api.get<PortalSchemas['PortalDependentsData']>('/portal/dependents')
      .then((res) => { setItems(res.data.items ?? []); setFailed(false); })
      .catch(() => setFailed(true));
  }, [attempt]);

  if (failed) return <LoadFailed what="esta lista" onRetry={() => { setFailed(false); setAttempt((n) => n + 1); }} />;

  if (!items) return <p className="flex items-center gap-2 text-sm text-slate-500"><Loader2 size={14} className="animate-spin" /> Cargando...</p>;
  if (items.length === 0) return <p className="text-sm text-slate-500">Aún no registras ninguno. Podrás hacerlo al reservar.</p>;

  return (
    <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5" data-portal-dependents>
      {items.map((item) => (
        <article key={item.id} data-dependent-card={item.name} className="rounded-2xl border border-slate-200 p-3.5 space-y-2">
          {editingId === item.id ? (
            <EditDependent
              item={item}
              onCancel={() => setEditingId(null)}
              onSaved={(row) => { setItems((current) => (current ?? []).map((i) => (i.id === row.id ? row : i))); setEditingId(null); }}
            />
          ) : (
          <>
          <div className="flex items-center gap-2.5">
            <span className="w-9 h-9 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center shrink-0"><PawPrint size={16} /></span>
            <div className="min-w-0">
              <p className="text-sm font-bold text-slate-800 truncate">{item.name}</p>
              <p className="text-xs text-slate-500 truncate">{[item.species, item.breed, ageOf(item.birth_date)].filter(Boolean).join(' · ') || 'Sin más datos'}</p>
            </div>
            <button type="button" data-action="edit-dependent" title="Corregir sus datos" aria-label={`Corregir los datos de ${item.name}`} onClick={() => setEditingId(item.id)} className="ml-auto p-1.5 rounded-lg text-slate-500 hover:text-brand-ink hover:bg-slate-100">
              <Pencil size={14} />
            </button>
          </div>
          <p className="text-xs text-slate-500">
            Última atención: {item.last_visit ? `${formatDate(item.last_visit.date.slice(0, 10), { day: 'numeric', month: 'short', year: 'numeric' })}${item.last_visit.service ? ` · ${item.last_visit.service}` : ''}` : 'aún ninguna'}
          </p>
          {item.controls.length > 0 && (
            <ul className="space-y-1" data-dependent-controls>
              {item.controls.map((control) => (
                <li key={control.id} className={`text-xs rounded-lg px-2.5 py-1.5 ${control.overdue ? 'bg-amber-50 text-amber-800' : 'bg-sky-50 text-sky-800'}`}>
                  <span className="font-bold">{control.label}</span>: {formatDate(control.due_date, { day: 'numeric', month: 'long' })}
                  {control.status === 'booked' ? ' · ya está agendado' : control.overdue ? ' · ya toca' : ''}
                </li>
              ))}
            </ul>
          )}
          {canBook && item.controls.some((c) => c.status !== 'booked') && (
            <button type="button" data-action="book-control" onClick={() => onBook({ serviceId: item.controls.find((c) => c.status !== 'booked')?.service_id, dependentId: item.id })} className="inline-flex items-center gap-1.5 text-xs font-bold text-brand-accent hover:text-brand-ink">
              <CalendarPlus size={14} /> Reservar control
            </button>
          )}
          </>
          )}
        </article>
      ))}
    </div>
  );
}
