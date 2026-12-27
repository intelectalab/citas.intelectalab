'use client';

import { useCallback, useEffect, useState } from 'react';
import { Images, Loader2, Pencil, Plus, Trash2 } from 'lucide-react';
import { api } from '@/lib/axios';
import { suggestPlural, useVocabulary } from '@/hooks/useVocabulary';
import Badge from '@/app/components/common/Badge';
import Button from '@/app/components/common/Button';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import LoadFailed from '@/app/components/common/LoadFailed';
import Select from '@/app/components/common/Select';
import { Pager } from '@/app/components/common/Pager';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { apiError } from '@/features/appointments/appointments';
import type { WorkPhoto, WorkPhotosPage } from '@/features/microsite/types';
import WorkForm from './WorkForm';

type Open = { kind: 'form'; photo: WorkPhoto | null } | { kind: 'remove'; photo: WorkPhoto };
const SIZES = [12, 24, 48];

export default function WorksPage() {
  const vocab = useVocabulary();
  const [page, setPage] = useState<WorkPhotosPage | null>(null);
  const [filters, setFilters] = useState({ professional_id: '', service_id: '', status: '', page: 1, per_page: 12 });
  const [open, setOpen] = useState<Open | null>(null);
  const [failed, setFailed] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = useCallback(() => {
    const params = Object.fromEntries(Object.entries(filters).filter(([, value]) => value !== ''));
    return api.get<WorkPhotosPage>('/work-photos', { params }).then((res) => {
      setPage(res.data);
      setFailed(false);
      if (res.data.meta.page > res.data.meta.pages) setFilters((current) => ({ ...current, page: res.data.meta.pages }));
    }).catch(() => setFailed(true));
  }, [filters]);

  useEffect(() => { load(); }, [load]);

  const filter = (part: Partial<typeof filters>) => setFilters((current) => ({ ...current, page: 1, ...part }));
  const saved = (message: string) => { setOpen(null); setNotice(message); load(); };

  const remove = async (photo: WorkPhoto) => {
    setBusy(true);
    setError('');
    try {
      saved((await api.delete<{ message: string }>(`/work-photos/${photo.id}`)).data.message);
    } catch (err) {
      setError(apiError(err, 'No se pudo eliminar la foto.'));
    } finally {
      setBusy(false);
    }
  };

  const filtered = Boolean(filters.professional_id || filters.service_id || filters.status);

  return (
    <div className="space-y-5 pb-10 font-sans" data-works-page>
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="flex items-center gap-2.5 text-2xl font-black tracking-tight text-brand-ink"><Images className="h-6 w-6 text-brand-accent" /> Fotos de trabajos</h1>
          <p className="text-sm font-medium text-slate-500">El antes y el después de lo que hace tu equipo. En tu página solo se ven las que tienen permiso.</p>
        </div>
        {page && <Button variant="primary" type="button" disabled={page.used >= page.max || page.professionals.length === 0} onClick={() => { setNotice(''); setOpen({ kind: 'form', photo: null }); }} className="inline-flex items-center gap-1.5" data-work-new><Plus size={16} /> Subir foto</Button>}
      </div>

      <SuccessAlert message={notice} />
      {page && !page.site_active && <p className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">Tu página por secciones todavía no está activa. Puedes guardar fotos desde ahora: se verán cuando se encienda.</p>}
      {failed && <LoadFailed what="las fotos" onRetry={load} />}

      {page && (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          {page.own_professional_id === null && <Select ariaLabel={vocab.pro} placeholder={`${vocab.pick('pro', 'Todos los', 'Todas las')} ${suggestPlural(vocab.pro).toLowerCase()}`} value={filters.professional_id} onChange={(e) => filter({ professional_id: String(e.target.value) })} options={page.professionals.map((p) => ({ value: p.id, label: p.name }))} />}
          <Select ariaLabel="Servicio" placeholder="Todos los servicios" value={filters.service_id} onChange={(e) => filter({ service_id: String(e.target.value) })} options={page.services.map((s) => ({ value: s.id, label: s.name }))} />
          <Select ariaLabel="Estado" placeholder="Publicadas y privadas" value={filters.status} onChange={(e) => filter({ status: String(e.target.value) })} options={[{ value: 'published', label: 'Publicadas' }, { value: 'private', label: 'Solo tu equipo' }]} />
        </div>
      )}

      {!page && !failed && <p className="flex items-center gap-2 text-sm text-slate-500"><Loader2 size={15} className="animate-spin" /> Cargando...</p>}
      {page && page.items.length === 0 && <p className="rounded-2xl border border-slate-200 bg-white px-5 py-10 text-center text-sm text-slate-600">{filtered ? 'No hay fotos con esos filtros.' : 'Todavía no hay fotos. Sube la primera: basta con la del resultado.'}</p>}

      {page && page.items.length > 0 && (
        <>
          <ul className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            {page.items.map((photo) => (
              <li key={photo.id} className="overflow-hidden rounded-2xl border border-slate-200 bg-white" data-work={photo.id} data-published={photo.published}>
                <div className={`grid gap-0.5 ${photo.before ? 'grid-cols-2' : ''}`}>
                  {([['Antes', photo.before], ['Después', photo.after]] as const).filter(([, url]) => url).map(([label, url]) => (
                    <figure key={label} className={`relative bg-slate-100 ${photo.before ? 'aspect-square' : 'aspect-[2/1]'}`}><img src={url!} alt={`${label}: ${photo.caption ?? photo.service?.name ?? 'trabajo'}`} loading="lazy" className="h-full w-full object-cover" /><figcaption className="absolute bottom-2 left-2 rounded-md bg-white px-2 py-0.5 text-xs font-bold text-slate-800">{label}</figcaption></figure>
                  ))}
                </div>
                <div className="space-y-2 p-4">
                  <div className="flex flex-wrap items-center gap-2">
                    <Badge bold nowrap tone={photo.published ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'}>{photo.published ? 'Publicada' : 'Solo tu equipo'}</Badge>
                    {!photo.consent && <Badge nowrap tone="bg-amber-50 text-amber-800">Sin permiso</Badge>}
                  </div>
                  {photo.caption && <p className="break-words text-sm font-bold text-slate-800">{photo.caption}</p>}
                  <p className="text-xs text-slate-600">{[photo.service?.name, photo.professional.name, photo.customer?.name].filter(Boolean).join(' · ')}</p>
                  {photo.consent && photo.consent_by && <p className="text-xs text-slate-500">Permiso registrado por {photo.consent_by}{photo.consent_at ? ` el ${new Date(photo.consent_at).toLocaleDateString('es-PE')}` : ''}</p>}
                  <div className="flex gap-2">
                    <button type="button" onClick={() => { setNotice(''); setOpen({ kind: 'form', photo }); }} className="inline-flex cursor-pointer items-center gap-1 rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-bold text-brand-ink hover:bg-slate-50" data-work-edit><Pencil size={13} /> Editar</button>
                    <button type="button" onClick={() => { setNotice(''); setError(''); setOpen({ kind: 'remove', photo }); }} className="inline-flex cursor-pointer items-center gap-1 rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-bold text-rose-700 hover:bg-rose-50" data-work-remove><Trash2 size={13} /> Eliminar</button>
                  </div>
                </div>
              </li>
            ))}
          </ul>
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div className="flex items-center gap-2 text-xs text-slate-600"><span>Fotos por página</span><div className="w-24"><Select ariaLabel="Fotos por página" clearable={false} value={filters.per_page} onChange={(e) => filter({ per_page: Number(e.target.value) })} options={SIZES.map((n) => ({ value: n, label: String(n) }))} /></div><span>{page.used} de {page.max.toLocaleString('es-PE')} usadas</span></div>
            {page.meta.pages > 1 && <Pager page={page.meta.page} pages={page.meta.pages} onChange={(next) => filter({ page: next })} />}
          </div>
        </>
      )}

      <FormDrawer isOpen={open !== null} onClose={() => setOpen(null)} title={open?.kind === 'remove' ? 'Eliminar foto' : open?.photo ? 'Editar foto' : 'Subir foto'} icon={<Images size={18} />}>
        {open?.kind === 'form' && page && <WorkForm key={open.photo?.id ?? 'new'} page={page} photo={open.photo} onClose={() => setOpen(null)} onSaved={saved} />}
        {open?.kind === 'remove' && (
          <div className="space-y-4">
            <p className="text-sm text-slate-600">Se elimina {open.photo.before ? 'el antes y el después' : 'la foto'} y deja de verse en tu página. No se puede recuperar.</p>
            <ErrorAlert message={error} />
            <DrawerFooter look="modern" onCancel={() => setOpen(null)} onSubmit={() => remove(open.photo)} saving={busy} savingLabel="Eliminando..." submitLabel="Eliminar" />
          </div>
        )}
      </FormDrawer>
    </div>
  );
}
