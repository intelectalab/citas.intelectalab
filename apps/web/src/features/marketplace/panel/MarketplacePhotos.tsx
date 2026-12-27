'use client';

import { useEffect, useRef, useState } from 'react';
import { ArrowDown, ArrowUp, Images, ImagePlus, Loader2, Trash2 } from 'lucide-react';
import { api } from '@/lib/axios';
import Button from '@/app/components/common/Button';
import SectionTitle from '@/app/components/common/SectionTitle';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { apiError } from '@/features/appointments/appointments';
import type { MarketplaceData } from './types';

const cardClass = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs p-6 space-y-4';

export default function MarketplacePhotos({ data, canEdit, onChange }: { data: MarketplaceData; canEdit: boolean; onChange: (payload: MarketplaceData) => void }) {
  const [previews, setPreviews] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const fileRef = useRef<HTMLInputElement>(null);
  const loaded = useRef<Record<string, string>>({});

  useEffect(() => {
    let alive = true;
    const wanted = new Set(data.photos.map((p) => p.id));
    Object.entries(loaded.current).forEach(([id, url]) => {
      if (!wanted.has(id)) {
        URL.revokeObjectURL(url);
        delete loaded.current[id];
      }
    });
    setPreviews({ ...loaded.current });
    data.photos.filter((p) => !loaded.current[p.id]).forEach((photo) => {
      api.get<Blob>(photo.url, { responseType: 'blob' })
        .then((res) => {
          if (!alive) return;
          loaded.current[photo.id] = URL.createObjectURL(res.data);
          setPreviews({ ...loaded.current });
        })
        .catch(() => undefined);
    });
    return () => { alive = false; };
  }, [data.photos]);

  useEffect(() => () => { Object.values(loaded.current).forEach((url) => URL.revokeObjectURL(url)); }, []);

  const run = async (key: string, action: () => Promise<{ data: MarketplaceData }>, fallback: string) => {
    try {
      setBusy(key);
      setError('');
      setNotice('');
      const res = await action();
      onChange(res.data);
      setNotice(res.data.message ?? '');
    } catch (err) {
      setError(apiError(err, fallback));
    } finally {
      setBusy('');
    }
  };

  const upload = (file: File) => {
    const body = new FormData();
    body.append('photo', file);
    run('upload', () => api.post<MarketplaceData>('/marketplace/photos', body, { headers: { 'Content-Type': 'multipart/form-data' } }), 'No se pudo subir la foto.')
      .finally(() => { if (fileRef.current) fileRef.current.value = ''; });
  };

  const move = (index: number, step: number) => {
    const ids = data.photos.map((p) => p.id);
    const target = index + step;
    if (target < 0 || target >= ids.length) return;
    [ids[index], ids[target]] = [ids[target], ids[index]];
    run(`move-${ids[target]}`, () => api.put<MarketplaceData>('/marketplace/photos/order', { ids }), 'No se pudo cambiar el orden.');
  };

  const count = data.photos.length;
  const limit = data.limits.photos;
  const full = count >= limit;

  return (
    <section className={cardClass} id="marketplace-photos" data-card="marketplace-photos">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <SectionTitle><Images className="w-4 h-4 text-brand-accent" /> Fotos de tu ficha</SectionTitle>
          <p className="text-xs text-slate-500 font-medium mt-1">Muestra tu local, tu equipo o tus trabajos. La primera foto es la que se ve primero. La portada sale de tu página de reservas.</p>
        </div>
        <span className="text-sm font-bold text-brand-ink" data-marketplace-photo-count>{count} de {limit}</span>
      </div>

      {count === 0 ? (
        <p className="text-sm text-slate-500">Todavía no subes fotos. Con 3 o más, tu ficha se ve mucho mejor.</p>
      ) : (
        <ul className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
          {data.photos.map((photo, index) => (
            <li key={photo.id} className="rounded-xl border border-slate-200 overflow-hidden bg-slate-50" data-marketplace-photo={photo.id}>
              <div className="aspect-[4/3] flex items-center justify-center bg-slate-100">
                {previews[photo.id] ? <img src={previews[photo.id]} alt={`Foto ${index + 1}`} className="w-full h-full object-cover" /> : <Loader2 size={18} className="animate-spin text-slate-500" />}
              </div>
              <div className="flex items-center justify-between gap-1 px-2 py-1.5">
                <span className="text-xs font-semibold text-slate-600">{index === 0 ? 'Primera' : `Foto ${index + 1}`}</span>
                {canEdit && (
                  <span className="flex items-center gap-0.5">
                    <button type="button" aria-label="Subir la foto" data-photo-up={photo.id} disabled={busy !== '' || index === 0} onClick={() => move(index, -1)} className="p-1.5 rounded-lg text-slate-600 hover:bg-white disabled:opacity-40"><ArrowUp size={14} /></button>
                    <button type="button" aria-label="Bajar la foto" data-photo-down={photo.id} disabled={busy !== '' || index === count - 1} onClick={() => move(index, 1)} className="p-1.5 rounded-lg text-slate-600 hover:bg-white disabled:opacity-40"><ArrowDown size={14} /></button>
                    <button type="button" aria-label="Quitar la foto" data-photo-remove={photo.id} disabled={busy !== ''} onClick={() => run(`remove-${photo.id}`, () => api.delete<MarketplaceData>(`/marketplace/photos/${photo.id}`), 'No se pudo quitar la foto.')} className="p-1.5 rounded-lg text-slate-600 hover:text-red-600 hover:bg-red-50 disabled:opacity-40"><Trash2 size={14} /></button>
                  </span>
                )}
              </div>
            </li>
          ))}
        </ul>
      )}

      {full && (
        <p className="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3" data-marketplace-photo-limit>
          Llegaste a las {limit} fotos que permite tu plan. Para subir otra, quita una. Los planes más altos permiten más fotos y el sello «Destacado» en el buscador.
        </p>
      )}

      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />

      {canEdit && (
        <div className="flex flex-wrap items-center gap-3">
          <input ref={fileRef} type="file" accept="image/png,image/jpeg,image/webp" className="hidden" onChange={(e) => e.target.files?.[0] && upload(e.target.files[0])} data-marketplace-photo-input />
          <Button variant="secondary" type="button" disabled={busy !== '' || full} onClick={() => fileRef.current?.click()} className="inline-flex items-center gap-1.5" data-marketplace-photo-upload>
            {busy === 'upload' ? <Loader2 size={15} className="animate-spin" /> : <ImagePlus size={15} />} Subir foto
          </Button>
          <span className="text-xs text-slate-500">JPG, PNG o WEBP de hasta 10 MB. En el celular puedes tomarla con la cámara.</span>
        </div>
      )}
    </section>
  );
}
