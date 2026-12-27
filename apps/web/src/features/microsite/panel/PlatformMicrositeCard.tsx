'use client';

import { useEffect, useState } from 'react';
import { LayoutTemplate } from 'lucide-react';
import { api } from '@/lib/axios';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import { Pager, usePaged } from '@/app/components/common/Pager';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import type { MicrositeRollout } from '../types';

export default function PlatformMicrositeCard({ canEdit }: { canEdit: boolean }) {
  const [data, setData] = useState<MicrositeRollout | null>(null);
  const [query, setQuery] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const needle = query.trim().toLowerCase();
  const paged = usePaged((data?.businesses ?? []).filter((row) => row.name.toLowerCase().includes(needle)));

  useEffect(() => {
    api.get<MicrositeRollout>('/admin/microsite').then((res) => setData(res.data)).catch((err) => setError(apiError(err, 'No se pudo cargar esta parte.')));
  }, []);

  const save = async (mode: MicrositeRollout['mode'], tenants: string[]) => {
    setBusy(true);
    setError('');
    setNotice('');
    try {
      const res = await api.put<MicrositeRollout>('/admin/microsite', { mode, tenants });
      setData(res.data);
      setNotice(res.data.message ?? '');
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="space-y-4 rounded-3xl border border-slate-200/80 bg-white p-5 shadow-xs sm:p-6" data-microsite-rollout={data?.mode}>
      <div>
        <h2 className="flex items-center gap-2 text-sm font-bold text-brand-ink"><LayoutTemplate className="h-4 w-4 text-brand-accent" /> Página por secciones de cada negocio</h2>
        <p className="mt-1 text-xs text-slate-500">Al encenderla, la página de reservas del negocio muestra su equipo, sus fotos y todos los comentarios con permiso, y es la única que aparece en Google. Prueba primero con algunos. Apagarla devuelve la página de siempre.</p>
      </div>
      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />
      {data && (
        <>
          <div className="max-w-xs">
            <Select ariaLabel="Quiénes la tienen" clearable={false} disabled={!canEdit || busy} value={data.mode} onChange={(e) => save(e.target.value as MicrositeRollout['mode'], data.tenants)} options={[{ value: 'off', label: 'Apagada' }, { value: 'some', label: 'Solo algunos negocios' }, { value: 'all', label: 'Todos los negocios' }]} />
          </div>
          {data.mode === 'some' && (
            <>
              <input aria-label="Buscar negocio" placeholder="Buscar negocio" value={query} onChange={(e) => { setQuery(e.target.value); paged.setPage(1); }} className={`${inputClass} max-w-xs`} />
              <ul className="divide-y divide-slate-100 rounded-2xl border border-slate-200">
                {paged.rows.map((row) => (
                  <li key={row.id} className="flex items-center justify-between gap-3 px-4 py-2.5" data-microsite-business={row.id}>
                    <span className="min-w-0"><b className="block truncate text-sm text-slate-800">{row.name}</b><span className="text-xs text-slate-500">{row.published ? `/reservar/${row.slug}` : 'Su página no está publicada'}</span></span>
                    <Switch checked={row.on} disabled={!canEdit || busy} label={`Página por secciones de ${row.name}`} onChange={(on) => save('some', on ? [...data.tenants, row.id] : data.tenants.filter((id) => id !== row.id))} />
                  </li>
                ))}
                {paged.rows.length === 0 && <li className="px-4 py-3 text-sm text-slate-500">No hay negocios con ese nombre.</li>}
              </ul>
              {paged.pages > 1 && <Pager page={paged.page} pages={paged.pages} onChange={paged.setPage} />}
            </>
          )}
        </>
      )}
    </section>
  );
}
