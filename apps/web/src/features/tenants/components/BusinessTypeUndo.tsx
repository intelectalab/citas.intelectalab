'use client';

import { useEffect, useState } from 'react';
import { Undo2 } from 'lucide-react';
import { api } from '@/lib/axios';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { apiError, formatDate } from '@/features/appointments/appointments';
import type { EmpresasConsolaSchemas } from '@/types/panel';

type ChangeEvent = EmpresasConsolaSchemas['BusinessTypeChangeEvent'];

const PARTS: Record<string, string> = { vocabulary: 'nombres', default_rules: 'reglas', dependents: 'dependientes' };

interface BusinessTypeUndoProps {
  tenantId: string;
  refreshKey: unknown;
  onDone: (message: string) => void;
  onError: (message: string) => void;
}

export default function BusinessTypeUndo({ tenantId, refreshKey, onDone, onError }: BusinessTypeUndoProps) {
  const [change, setChange] = useState<ChangeEvent | null>(null);
  const [confirm, setConfirm] = useState(false);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api.get<{ change: ChangeEvent | null }>(`/tenants/${tenantId}/business-type/last-change`)
      .then((res) => setChange(res.data.change))
      .catch(() => setChange(null));
  }, [tenantId, refreshKey]);

  if (!change) return null;

  const parts = change.parts.map((part) => PARTS[part] ?? part).join(', ');
  const when = change.at ? formatDate(change.at.slice(0, 10), { day: 'numeric', month: 'long', year: 'numeric' }) : '';

  const undo = async () => {
    try {
      setBusy(true);
      const res = await api.post<{ message: string; change: ChangeEvent | null }>(`/tenants/${tenantId}/business-type/undo`);
      setChange(res.data.change);
      setConfirm(false);
      onDone(res.data.message);
    } catch (err) {
      setConfirm(false);
      onError(apiError(err, 'No se pudo deshacer el cambio.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="flex items-start justify-between gap-3 p-3 mb-4 rounded-2xl border border-slate-200 bg-slate-50" data-business-type-undo>
      <div className="min-w-0 text-xs text-slate-600">
        <span className="block font-bold text-slate-700">Último cambio: {change.label.toLowerCase()}</span>
        <span>{[when, parts].filter(Boolean).join(' · ')}</span>
      </div>
      <button type="button" data-action="undo-business-type" disabled={busy} onClick={() => setConfirm(true)} className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-bold text-brand-ink bg-white border border-slate-200 rounded-xl hover:bg-slate-100 transition-colors shrink-0 disabled:opacity-50">
        <Undo2 size={13} /> Deshacer
      </button>
      <AppModal
        isOpen={confirm}
        type="confirm"
        title="¿Deshacer el último cambio del rubro?"
        message="La empresa vuelve a los nombres, reglas, dependientes y módulos que tenía antes de ese cambio. Sus servicios, clientes y citas no se tocan. Se le avisa a quien la administra."
        confirmText="Sí, deshacer"
        cancelText="Cancelar"
        isLoading={busy}
        onConfirm={undo}
        onClose={() => setConfirm(false)}
      />
    </div>
  );
}
