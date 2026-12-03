'use client';

import { useEffect, useState } from 'react';
import { ArrowRight, Layers, Loader2 } from 'lucide-react';
import Button from '@/app/components/common/Button';
import { ErrorAlert } from '@/app/components/common/Alert';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';

interface Change { key: string; label: string; from: string | null; to: string | null }

interface Preview {
  from: string | null;
  to: string;
  words: Change[];
  modules: { turn_off: string[]; turn_on: string[] };
  rules: Change[];
  dependents: { from: boolean; to: boolean; kind: string | null } | null;
  catalog: { blocked: boolean; categories: number; services: number; record_template: string | null; rooms: number; packages: number; memberships: number } | null;
  untouched: string;
}

interface Props {
  tenantId: string;
  businessTypeId: string;
  installTemplate: boolean;
  open: boolean;
  busy: boolean;
  onClose: () => void;
  onConfirm: () => void;
}

const box = 'rounded-2xl border border-slate-200 p-4 space-y-2';
const title = 'text-xs font-bold uppercase tracking-wider text-slate-500';

export default function BusinessTypeChangePreview({ tenantId, businessTypeId, installTemplate, open, busy, onClose, onConfirm }: Props) {
  const [preview, setPreview] = useState<Preview | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!open) return;
    setPreview(null);
    setError('');
    api.get(`/tenants/${tenantId}/business-type/preview`, { params: { business_type_id: businessTypeId, install_template: installTemplate ? 1 : 0 } })
      .then((res) => setPreview(res.data))
      .catch((err) => setError(apiError(err, 'No se pudo armar el resumen del cambio.')));
  }, [open, tenantId, businessTypeId, installTemplate]);

  const nothing = preview && preview.words.length === 0 && preview.rules.length === 0 && preview.modules.turn_off.length === 0 && preview.modules.turn_on.length === 0 && !preview.dependents && !preview.catalog;

  return (
    <FormDrawer isOpen={open} onClose={onClose} title="Antes de cambiar el rubro" subtitle="Revisa lo que va a cambiar" icon={<Layers size={18} />}>
      <div className="space-y-4" data-business-type-preview>
        <ErrorAlert message={error} />
        {!preview && !error && <p className="flex items-center gap-2 text-sm text-slate-500"><Loader2 size={16} className="animate-spin" /> Armando el resumen...</p>}

        {preview && (
          <>
            <p className="flex flex-wrap items-center gap-2 text-sm font-semibold text-slate-800">
              {preview.from ?? 'Sin rubro'} <ArrowRight size={14} className="text-slate-400" /> {preview.to}
            </p>

            {nothing && <p className="text-sm text-slate-600">Con este cambio no cambian sus nombres, reglas ni módulos.</p>}

            {preview.words.length > 0 && (
              <div className={box} data-preview-words>
                <p className={title}>Nombres</p>
                {preview.words.map((w) => <p key={w.key} className="text-sm text-slate-700">{w.label}: <span className="line-through text-slate-400">{w.from}</span> → <span className="font-semibold">{w.to}</span></p>)}
              </div>
            )}

            {(preview.modules.turn_off.length > 0 || preview.modules.turn_on.length > 0) && (
              <div className={box} data-preview-modules>
                <p className={title}>Módulos</p>
                {preview.modules.turn_off.length > 0 && <p className="text-sm text-slate-700">Se apagan: <span className="font-semibold">{preview.modules.turn_off.join(', ')}</span></p>}
                {preview.modules.turn_on.length > 0 && <p className="text-sm text-slate-700">Se encienden: <span className="font-semibold">{preview.modules.turn_on.join(', ')}</span></p>}
              </div>
            )}

            {preview.rules.length > 0 && (
              <div className={box} data-preview-rules>
                <p className={title}>Reglas ({preview.rules.length})</p>
                {preview.rules.map((r) => <p key={r.key} className="text-sm text-slate-700">{r.label}: <span className="text-slate-400">{r.from}</span> → <span className="font-semibold">{r.to}</span></p>)}
              </div>
            )}

            {preview.dependents && (
              <div className={box}>
                <p className={title}>Dependientes</p>
                <p className="text-sm text-slate-700">{preview.dependents.to ? `Se empieza a registrar ${preview.dependents.kind ? preview.dependents.kind.toLowerCase() : 'dependientes'} en cada cita.` : 'Se deja de pedir el dependiente en las citas.'}</p>
              </div>
            )}

            {preview.catalog && (
              <div className={box} data-preview-catalog>
                <p className={title}>Catálogo inicial</p>
                {preview.catalog.blocked
                  ? <p className="text-sm text-amber-700">No se copia: la empresa ya tiene servicios o categorías.</p>
                  : <p className="text-sm text-slate-700">Se agregan {preview.catalog.categories} categorías y {preview.catalog.services} servicios{preview.catalog.record_template ? `, la ficha «${preview.catalog.record_template}»` : ''}{preview.catalog.rooms ? `, ${preview.catalog.rooms} salas o equipos` : ''}{preview.catalog.packages ? `, ${preview.catalog.packages} paquetes` : ''}{preview.catalog.memberships ? ` y ${preview.catalog.memberships} membresías` : ''}.</p>}
              </div>
            )}

            <p className="text-xs text-slate-500">{preview.untouched}</p>

            <div className="flex flex-wrap justify-end gap-2 pt-2">
              <Button variant="secondary" type="button" onClick={onClose}>Volver</Button>
              <Button variant="primary" type="button" disabled={busy} onClick={onConfirm} data-preview-confirm>Cambiar el rubro</Button>
            </div>
          </>
        )}
      </div>
    </FormDrawer>
  );
}
