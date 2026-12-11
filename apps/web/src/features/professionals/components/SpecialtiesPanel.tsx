'use client';

import { useEffect, useState } from 'react';
import { Award, Check, Pencil, Plus, Trash2, X } from 'lucide-react';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import type { ConfiguracionSchemas } from '@/types/panel';

type Specialty = ConfiguracionSchemas['Specialty'];

interface Props {
  isOpen: boolean;
  onClose: () => void;
  onChanged: () => void;
}

export default function SpecialtiesPanel({ isOpen, onClose, onChanged }: Props) {
  const { can } = useAuth();
  const vocab = useVocabulary();
  const [rows, setRows] = useState<Specialty[]>([]);
  const [name, setName] = useState('');
  const [editing, setEditing] = useState<{ id: string; name: string } | null>(null);
  const [removing, setRemoving] = useState<Specialty | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const pros = (count: number) => `${count} ${count === 1 ? vocab.pro.toLowerCase() : vocab.pros.toLowerCase()}`;

  const load = () => {
    api.get<Specialty[]>('/specialties')
      .then((res) => setRows(Array.isArray(res.data) ? res.data : []))
      .catch((err) => setError(apiError(err, 'No se pudieron cargar las especialidades.')));
  };

  useEffect(() => {
    if (!isOpen) return;
    setError('');
    setNotice('');
    setEditing(null);
    setName('');
    load();
  }, [isOpen]);

  const create = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!name.trim()) return;
    try {
      setBusy(true);
      setError('');
      await api.post('/specialties', { name: name.trim() });
      setNotice(`Se creó la especialidad «${name.trim()}».`);
      setName('');
      load();
      onChanged();
    } catch (err) {
      setError(apiError(err, 'No se pudo crear la especialidad.'));
    } finally {
      setBusy(false);
    }
  };

  const save = async () => {
    if (!editing || !editing.name.trim()) return;
    try {
      setBusy(true);
      setError('');
      await api.put(`/specialties/${editing.id}`, { name: editing.name.trim() });
      setNotice('Nombre cambiado. Se ve así en todos los que la tienen.');
      setEditing(null);
      load();
      onChanged();
    } catch (err) {
      setError(apiError(err, 'No se pudo cambiar el nombre.'));
    } finally {
      setBusy(false);
    }
  };

  const remove = async () => {
    if (!removing) return;
    try {
      setBusy(true);
      setError('');
      await api.delete(`/specialties/${removing.id}`);
      setNotice(`Se eliminó la especialidad «${removing.name}».`);
      setRemoving(null);
      load();
      onChanged();
    } catch (err) {
      setError(apiError(err, 'No se pudo eliminar la especialidad.'));
      setRemoving(null);
    } finally {
      setBusy(false);
    }
  };

  return (
    <>
      <FormDrawer isOpen={isOpen} onClose={removing ? () => {} : onClose} title="Especialidades" subtitle={`Las que se eligen en la ficha de cada ${vocab.pro.toLowerCase()}.`} icon={<Award size={20} />}>
        <div className="space-y-6 pb-4" data-specialties-panel>
          <ErrorAlert message={error} />
          <SuccessAlert message={notice} />

          {rows.length === 0 ? (
            <p className="text-sm text-slate-500">Aún no hay especialidades.</p>
          ) : (
            <ul className="border border-slate-200 rounded-xl divide-y divide-slate-100">
              {rows.map((row) => (
                <li key={row.id} className="px-4 py-3" data-specialty={row.id}>
                  {editing?.id === row.id ? (
                    <div className="space-y-3">
                      <input
                        aria-label="Nombre de la especialidad"
                        maxLength={150}
                        value={editing.name}
                        onChange={(e) => setEditing({ ...editing, name: e.target.value })}
                        onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); save(); } }}
                        className={inputClass}
                      />
                      <div className="flex justify-end gap-2">
                        <button type="button" onClick={() => setEditing(null)} className="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-semibold text-slate-600 bg-slate-100 hover:bg-slate-200 rounded-lg">
                          <X size={13} /> Cancelar
                        </button>
                        <button type="button" data-save-specialty disabled={busy || !editing.name.trim()} onClick={save} className="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-semibold text-white bg-brand hover:bg-brand-hover rounded-lg disabled:opacity-50">
                          <Check size={13} /> Guardar
                        </button>
                      </div>
                    </div>
                  ) : (
                    <div className="flex items-center gap-3">
                      <span className="flex-1 min-w-0 text-sm font-semibold text-slate-800 truncate">{row.name}</span>
                      <span className="text-xs text-slate-500 whitespace-nowrap">{pros(row.professionals_count ?? 0)}</span>
                      {can('professionals.edit') && (
                        <button type="button" title={`Cambiar el nombre de ${row.name}`} data-edit-specialty={row.id} onClick={() => setEditing({ id: row.id, name: row.name })} className="p-1.5 text-slate-500 hover:text-brand-ink hover:bg-slate-100 rounded-lg">
                          <Pencil size={14} />
                        </button>
                      )}
                      {can('professionals.delete') && (
                        <button type="button" title={`Eliminar ${row.name}`} data-delete-specialty={row.id} onClick={() => setRemoving(row)} className="p-1.5 text-slate-500 hover:text-red-600 hover:bg-red-50 rounded-lg">
                          <Trash2 size={14} />
                        </button>
                      )}
                    </div>
                  )}
                </li>
              ))}
            </ul>
          )}

          {can('professionals.create') && (
            <form onSubmit={create} className="space-y-3 p-4 bg-slate-50 border border-slate-200/80 rounded-xl" data-new-specialty-form>
              <div>
                <label htmlFor="new-specialty-name" className={labelClass}>Nueva especialidad</label>
                <input id="new-specialty-name" maxLength={150} placeholder="Ej. Ortodoncia, Masajes, Coloración" value={name} onChange={(e) => setName(e.target.value)} className={inputClass} />
              </div>
              <div className="flex justify-end">
                <button type="submit" disabled={busy || !name.trim()} className="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-semibold text-white bg-brand hover:bg-brand-hover rounded-lg disabled:opacity-50">
                  <Plus size={15} /> Agregar
                </button>
              </div>
            </form>
          )}
        </div>
      </FormDrawer>

      <AppModal
        isOpen={Boolean(removing)}
        variant="danger"
        title="Eliminar especialidad"
        message={
          <p>
            Se eliminará <strong>{removing?.name}</strong>.
            {(removing?.professionals_count ?? 0) > 0
              ? ` La tienen ${pros(removing?.professionals_count ?? 0)}: se les quitará de su ficha. Sus citas y su historial no cambian.`
              : ` Ningún ${vocab.pro.toLowerCase()} la tiene.`}
          </p>
        }
        confirmText="Sí, eliminar"
        cancelText="No, mantenerla"
        isLoading={busy}
        onConfirm={remove}
        onClose={() => setRemoving(null)}
      />
    </>
  );
}
