'use client';

import { useEffect, useState } from 'react';
import { Store } from 'lucide-react';
import { api } from '@/lib/axios';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Button from '@/app/components/common/Button';
import { ErrorAlert } from '@/app/components/common/Alert';
import { apiError } from '@/features/appointments/appointments';
import type { BranchOption } from '../access';

interface UserBranchesDrawerProps {
  isOpen: boolean;
  onClose: () => void;
  userId: string;
  name: string;
  mainBranch: BranchOption | null;
  extra: BranchOption[];
  branches: BranchOption[];
  onSaved: (message: string) => void;
}

export default function UserBranchesDrawer({ isOpen, onClose, userId, name, mainBranch, extra, branches, onSaved }: UserBranchesDrawerProps) {
  const [chosen, setChosen] = useState<string[]>([]);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!isOpen) return;
    setChosen(extra.map((branch) => branch.id));
    setError('');
  }, [isOpen, extra]);

  const toggle = (id: string) => setChosen((current) => (current.includes(id) ? current.filter((item) => item !== id) : [...current, id]));

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      setSaving(true);
      setError('');
      const res = await api.put<{ message: string }>(`/access/users/${userId}/branches`, { extra_branch_ids: chosen });
      onSaved(res.data.message);
      onClose();
    } catch (err) {
      setError(apiError(err, 'No se pudieron guardar las sedes.'));
    } finally {
      setSaving(false);
    }
  };

  const others = branches.filter((branch) => branch.id !== mainBranch?.id);

  return (
    <FormDrawer isOpen={isOpen} onClose={onClose} title={`Sedes de ${name}`} subtitle="Para quien trabaja en más de una sede" icon={<Store size={18} />}>
      <form onSubmit={save} className="space-y-5" data-user-branches>
        {error && <ErrorAlert message={error} />}

        <p className="text-sm text-slate-600">
          Su sede principal es <strong>{mainBranch?.name ?? 'ninguna'}</strong>. Marca las otras sedes en las que también trabaja.
          Al entrar, elige arriba con qué sede trabaja en ese momento y ve solo lo de esa sede.
        </p>

        {others.length === 0 ? (
          <p className="text-sm text-slate-500">Tu empresa no tiene otras sedes activas.</p>
        ) : (
          <div className="divide-y divide-slate-100 border border-slate-200 rounded-xl bg-white">
            {others.map((branch) => (
              <label key={branch.id} className="flex items-center gap-3 px-4 py-3 text-sm font-semibold text-slate-700 cursor-pointer" data-branch-option={branch.id}>
                <input type="checkbox" checked={chosen.includes(branch.id)} onChange={() => toggle(branch.id)} className="rounded border-slate-300 text-brand-ink focus:ring-brand" />
                {branch.name}
              </label>
            ))}
          </div>
        )}

        <div className="flex justify-end gap-2 pt-2">
          <Button type="button" variant="secondary" onClick={onClose}>Cancelar</Button>
          <Button type="submit" variant="primary" disabled={saving || !mainBranch}>{saving ? 'Guardando...' : 'Guardar sedes'}</Button>
        </div>
      </form>
    </FormDrawer>
  );
}
