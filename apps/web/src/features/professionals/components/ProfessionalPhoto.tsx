'use client';

import { inkOn } from '@/lib/brand';
import { useEffect, useRef, useState } from 'react';
import { Camera, Loader2, Trash2 } from 'lucide-react';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';

interface ProfessionalPhotoProps {
  professionalId: string;
  photoUrl?: string | null;
  initials: string;
  color?: string | null;
  canEdit: boolean;
  onChanged: (photoUrl: string | null) => void;
  onError: (message: string) => void;
}

export default function ProfessionalPhoto({ professionalId, photoUrl, initials, color, canEdit, onChanged, onError }: ProfessionalPhotoProps) {
  const [loaded, setLoaded] = useState<{ key: string; url: string } | null>(null);
  const [busy, setBusy] = useState(false);
  const [menu, setMenu] = useState(false);
  const input = useRef<HTMLInputElement>(null);
  const src = photoUrl && loaded?.key === photoUrl ? loaded.url : null;

  useEffect(() => {
    if (!photoUrl) return;
    let url: string | null = null;
    api.get<Blob>(`/professionals/${professionalId}/photo`, { responseType: 'blob', params: { v: photoUrl } })
      .then((res) => { url = URL.createObjectURL(res.data); setLoaded({ key: photoUrl, url }); })
      .catch(() => setLoaded(null));
    return () => { if (url) URL.revokeObjectURL(url); };
  }, [professionalId, photoUrl]);

  const upload = async (file: File | undefined) => {
    if (!file) return;
    if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type)) {
      onError('La foto debe ser una imagen PNG, JPG o WEBP.');
      return;
    }
    if (file.size > 2 * 1024 * 1024) {
      onError('La foto pesa más de 2 MB. Usa una más liviana.');
      return;
    }
    try {
      setBusy(true);
      const form = new FormData();
      form.append('photo', file);
      const res = await api.post<{ photo_url: string }>(`/professionals/${professionalId}/photo`, form, { headers: { 'Content-Type': 'multipart/form-data' } });
      onChanged(res.data.photo_url);
    } catch (err) {
      onError(apiError(err, 'No se pudo guardar la foto.'));
    } finally {
      setBusy(false);
      setMenu(false);
    }
  };

  const remove = async () => {
    try {
      setBusy(true);
      await api.delete(`/professionals/${professionalId}/photo`);
      onChanged(null);
    } catch (err) {
      onError(apiError(err, 'No se pudo quitar la foto.'));
    } finally {
      setBusy(false);
      setMenu(false);
    }
  };

  const face = src
    ? <img src={src} alt="Foto" className="w-full h-full object-cover" data-professional-photo />
    : <span className="text-base font-black">{initials}</span>;

  return (
    <div className="relative shrink-0" data-photo-box>
      <span
        className="w-14 h-14 rounded-2xl bg-brand text-brand-soft flex items-center justify-center overflow-hidden"
        style={!src && color ? { backgroundColor: color, color: inkOn(color) } : undefined}
      >
        {busy ? <Loader2 size={18} className="animate-spin" /> : face}
      </span>
      {canEdit && (
        <>
          <button
            type="button"
            data-action="change-photo"
            title={src ? 'Cambiar o quitar la foto' : 'Poner una foto'}
            aria-label={src ? 'Cambiar o quitar la foto' : 'Poner una foto'}
            disabled={busy}
            onClick={() => (src ? setMenu((open) => !open) : input.current?.click())}
            className="absolute -bottom-1 -right-1 p-1 rounded-full bg-white border border-slate-200 text-slate-600 shadow-sm hover:text-brand-ink"
          >
            <Camera size={12} />
          </button>
          {menu && src && (
            <div className="absolute z-20 left-0 top-16 w-40 rounded-xl border border-slate-200 bg-white shadow-lg p-1" role="menu">
              <button type="button" role="menuitem" data-photo-change onClick={() => input.current?.click()} className="w-full flex items-center gap-2 px-2.5 py-1.5 text-xs text-slate-700 rounded-lg hover:bg-slate-50">
                <Camera size={13} /> Cambiar foto
              </button>
              <button type="button" role="menuitem" data-photo-remove onClick={remove} className="w-full flex items-center gap-2 px-2.5 py-1.5 text-xs text-rose-700 rounded-lg hover:bg-rose-50">
                <Trash2 size={13} /> Quitar foto
              </button>
            </div>
          )}
          <input ref={input} type="file" accept="image/png,image/jpeg,image/webp" className="hidden" data-photo-input onChange={(e) => { upload(e.target.files?.[0]); e.target.value = ''; }} />
        </>
      )}
    </div>
  );
}
