'use client';

import { useEffect, useState } from 'react';
import { Eye, History, RotateCcw } from 'lucide-react';
import { api } from '@/lib/axios';
import { ErrorAlert } from '@/app/components/common/Alert';
import { PagedList } from '@/app/components/common/Pager';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { apiError } from '@/features/appointments/appointments';
import { momentOf } from '@/features/sales/sales';

interface Version {
  id: string;
  number: number;
  reason: string;
  reason_label: string;
  restored_from: number | null;
  by: string | null;
  at: string;
  summary: string;
  changes?: string | null;
  current: boolean;
}

interface Snapshot {
  template?: { categories?: { name: string; services?: { name: string; code?: string; price?: number; duration_minutes?: number }[] }[]; record_template?: { name?: string } | null };
  default_rules?: Record<string, unknown>;
  modules_off?: string[];
  vocabulary?: Record<string, string>;
}

interface Props {
  typeId: string;
  refreshKey: number;
  onRestored: (message: string) => void;
}

export default function BusinessTypeVersions({ typeId, refreshKey, onRestored }: Props) {
  const [versions, setVersions] = useState<Version[] | null>(null);
  const [ready, setReady] = useState(true);
  const [error, setError] = useState('');
  const [viewing, setViewing] = useState<(Version & { snapshot: Snapshot }) | null>(null);
  const [restoring, setRestoring] = useState<Version | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api.get(`/admin/business-types/${typeId}/versions`)
      .then((res) => { setVersions(res.data.versions); setReady(res.data.ready); setError(''); })
      .catch((err) => setError(apiError(err, 'No se pudo cargar el historial de versiones.')));
  }, [typeId, refreshKey]);

  const view = (version: Version) => {
    api.get(`/admin/business-types/${typeId}/versions/${version.number}`)
      .then((res) => setViewing(res.data))
      .catch((err) => setError(apiError(err, 'No se pudo abrir esa versión.')));
  };

  const restore = async () => {
    if (!restoring) return;
    setBusy(true);
    try {
      const res = await api.post(`/admin/business-types/${typeId}/versions/${restoring.number}/restore`);
      setRestoring(null);
      setViewing(null);
      onRestored(res.data.message ?? 'Listo.');
    } catch (err) {
      setError(apiError(err, 'No se pudo volver a esa versión.'));
      setRestoring(null);
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden" data-business-type-versions>
      <div className="flex items-center gap-2 px-5 py-3.5 border-b border-slate-100">
        <History size={16} className="text-brand-accent" />
        <h3 className="text-sm font-bold text-slate-800">Versiones de la plantilla</h3>
      </div>
      <div className="px-5 pt-3"><ErrorAlert message={error} /></div>
      {!ready && <p className="px-5 py-3 text-xs text-amber-700">Falta actualizar la base de datos para guardar las versiones.</p>}
      {versions && (
        <PagedList
          items={versions}
          empty="Todavía no hay versiones guardadas."
          renderRow={(v) => (
            <li key={v.id} className="px-5 py-3 flex items-start justify-between gap-3" data-version={v.number}>
              <div className="min-w-0">
                <p className="text-sm font-semibold text-slate-800">
                  Versión {v.number}
                  {v.current && <span className="ml-2 px-2 py-0.5 rounded-md bg-emerald-50 text-emerald-700 text-[11px] font-bold">La que usa ahora</span>}
                </p>
                <p className="text-xs text-slate-500">{v.reason_label}{v.restored_from ? ` (la ${v.restored_from})` : ''} · {momentOf(v.at)}{v.by ? ` · ${v.by}` : ''}</p>
                <p className="text-xs text-slate-400">{v.summary}{v.changes ? ` · ${v.changes}` : ''}</p>
              </div>
              <div className="flex items-center gap-1 shrink-0">
                <button type="button" onClick={() => view(v)} aria-label={`Ver la versión ${v.number}`} data-version-view={v.number} className="p-1.5 text-slate-400 hover:text-brand-accent hover:bg-brand-soft/20 rounded-lg transition-colors"><Eye size={16} /></button>
                {!v.current && (
                  <button type="button" onClick={() => setRestoring(v)} aria-label={`Volver a la versión ${v.number}`} data-version-restore={v.number} className="p-1.5 text-slate-400 hover:text-brand-accent hover:bg-brand-soft/20 rounded-lg transition-colors"><RotateCcw size={16} /></button>
                )}
              </div>
            </li>
          )}
        />
      )}

      <FormDrawer isOpen={!!viewing} onClose={() => setViewing(null)} title={viewing ? `Versión ${viewing.number}` : ''} subtitle={viewing ? `${viewing.reason_label} · ${momentOf(viewing.at)}` : ''} icon={<History size={18} />}>
        {viewing && (
          <div className="space-y-4" data-version-detail={viewing.number}>
            <p className="text-sm text-slate-600">{viewing.summary}</p>
            {viewing.snapshot.template?.record_template?.name && <p className="text-sm text-slate-600">Ficha: <span className="font-semibold">{viewing.snapshot.template.record_template.name}</span></p>}
            {(viewing.snapshot.template?.categories ?? []).map((category) => (
              <div key={category.name} className="rounded-xl border border-slate-200">
                <p className="px-4 py-2 text-sm font-bold text-slate-800 bg-slate-50/85 border-b border-slate-200">{category.name}</p>
                <ul className="divide-y divide-slate-100">
                  {(category.services ?? []).map((service) => (
                    <li key={service.code || service.name} className="px-4 py-2 flex justify-between gap-3 text-sm">
                      <span className="text-slate-700">{service.name}</span>
                      <span className="text-slate-500 shrink-0">S/ {Number(service.price ?? 0).toFixed(2)} · {service.duration_minutes ?? 0} min</span>
                    </li>
                  ))}
                </ul>
              </div>
            ))}
            {!viewing.current && (
              <div className="flex justify-end pt-2">
                <button type="button" onClick={() => setRestoring(viewing)} className="inline-flex items-center gap-1.5 px-5 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover shadow-sm transition-colors">
                  <RotateCcw size={14} /> Volver a esta versión
                </button>
              </div>
            )}
          </div>
        )}
      </FormDrawer>

      <AppModal
        isOpen={!!restoring}
        type="confirm"
        variant="danger"
        title={restoring ? `¿Volver a la versión ${restoring.number}?` : ''}
        message="El rubro vuelve a los servicios, ficha, reglas, módulos y vocabulario de esa versión. La versión de ahora queda guardada en el historial. Las empresas que ya usan este rubro no cambian hasta que les apliques los cambios."
        confirmText="Volver a esta versión"
        cancelText="Cancelar"
        onConfirm={restore}
        onClose={() => setRestoring(null)}
        isLoading={busy}
      />
    </section>
  );
}
