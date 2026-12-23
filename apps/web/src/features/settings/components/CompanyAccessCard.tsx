'use client';

import { useState } from 'react';
import { KeyRound } from 'lucide-react';
import { api } from '@/lib/axios';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { apiError } from '@/features/appointments/appointments';
import { useVocabulary } from '@/hooks/useVocabulary';
import type { ConfiguracionSchemas } from '@/types/panel';

interface CompanyAccessCardProps {
  canSave: boolean;
  allowSignup: boolean;
  onChanged: (values: { allow_customer_signup?: boolean; code?: string }) => void;
}

export default function CompanyAccessCard({ canSave, allowSignup, onChanged }: CompanyAccessCardProps) {
  const vocab = useVocabulary();
  const clients = `${vocab.pick('client', 'Los', 'Las')} ${vocab.clients.toLowerCase()}`;
  const [saving, setSaving] = useState(false);
  const [asking, setAsking] = useState(false);
  const [changing, setChanging] = useState(false);
  const [notice, setNotice] = useState('');
  const [error, setError] = useState('');

  const toggle = async (next: boolean) => {
    try {
      setSaving(true);
      setError('');
      const res = await api.put<ConfiguracionSchemas['CompanySignup']>('/tenant-settings/signup', { allow: next });
      onChanged({ allow_customer_signup: res.data.allow_customer_signup });
      setNotice(res.data.message);
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally {
      setSaving(false);
    }
  };

  const regenerate = async () => {
    try {
      setChanging(true);
      setError('');
      const res = await api.post<ConfiguracionSchemas['CompanyCode']>('/tenant-settings/code', { confirm: true });
      onChanged({ code: res.data.code });
      setNotice(res.data.message);
      setAsking(false);
    } catch (err) {
      setError(apiError(err, 'No se pudo cambiar el código.'));
      setAsking(false);
    } finally {
      setChanging(false);
    }
  };

  return (
    <div className="space-y-3" data-company-access>
      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />

      <div className="flex items-start justify-between gap-3 border border-slate-200 rounded-xl px-4 py-3" data-signup-toggle>
        <div className="min-w-0">
          <span className="block text-sm font-semibold text-slate-800">{clients} pueden crear su cuenta sin tu ayuda</span>
          <span className="block text-xs text-slate-500">
            {allowSignup
              ? 'Cualquiera puede registrarse desde tu página de reservas, sin código, o desde la pantalla de ingreso con el código de empresa.'
              : `Nadie puede registrarse por su cuenta: tu equipo registra a cada ${vocab.client.toLowerCase()} y le da acceso al portal.`}
          </span>
        </div>
        <Switch checked={allowSignup} disabled={!canSave || saving} onChange={toggle} label={`${clients} pueden crear su cuenta sin tu ayuda`} />
      </div>

      {canSave && (
        <div className="flex flex-wrap items-center justify-between gap-3 border border-slate-200 rounded-xl px-4 py-3">
          <div className="min-w-0">
            <span className="block text-sm font-semibold text-slate-800">Cambiar el código de empresa</span>
            <span className="block text-xs text-slate-500">Úsalo si el código se compartió donde no debía, por ejemplo en redes sociales.</span>
          </div>
          <button type="button" data-action="regenerate-code" onClick={() => setAsking(true)} className="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-bold text-brand-accent border border-slate-200 rounded-xl hover:bg-slate-50 transition-colors">
            <KeyRound size={14} /> Código nuevo
          </button>
        </div>
      )}

      <AppModal
        isOpen={asking}
        type="confirm"
        variant="danger"
        title="¿Cambiar el código de empresa?"
        message={
          <span className="block space-y-2 text-sm text-slate-600">
            <span className="block">Se crea un código nuevo y el actual deja de servir de inmediato.</span>
            <span className="block text-xs text-slate-500">
              {clients} que ya tienen cuenta siguen entrando igual. Pero quien quiera registrarse, el kiosko de la cola y el enlace o QR del libro de reclamaciones usarán el código nuevo: vuelve a imprimir los QR y cambia el código donde lo hayas publicado.
            </span>
          </span>
        }
        confirmText="Sí, crear uno nuevo"
        cancelText="Cancelar"
        isLoading={changing}
        maxWidth="max-w-lg"
        onConfirm={regenerate}
        onClose={() => setAsking(false)}
      />
    </div>
  );
}
