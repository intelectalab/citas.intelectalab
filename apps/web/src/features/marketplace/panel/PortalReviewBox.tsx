'use client';

import { useEffect, useRef, useState } from 'react';
import { ImagePlus, Loader2, Star, Trash2 } from 'lucide-react';
import { api } from '@/lib/axios';
import Switch from '@/app/components/common/Switch';
import { apiError } from '@/features/appointments/appointments';
import Stars from './Stars';
import { REVIEW_PHOTO_ACCEPT, reviewPhotoProblem } from '../reviewPhoto';
import type { PortalReview } from './types';

export default function PortalReviewBox({ review }: { review: PortalReview }) {
  const [shown, setShown] = useState(review.shown);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<{ ok: boolean; text: string } | null>(null);
  const [hasPhoto, setHasPhoto] = useState(review.photo);
  const [version, setVersion] = useState(0);
  const [preview, setPreview] = useState('');
  const fileRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    if (!review.answered || !hasPhoto) return;
    let alive = true;
    let url = '';
    api.get<Blob>(`/portal/surveys/${review.id}/photo`, { responseType: 'blob' })
      .then((res) => {
        if (!alive) return;
        url = URL.createObjectURL(res.data);
        setPreview(url);
      })
      .catch(() => undefined);
    return () => {
      alive = false;
      if (url) URL.revokeObjectURL(url);
    };
  }, [review.answered, review.id, hasPhoto, version]);

  if (!review.answered) {
    if (!review.url) return null;
    return (
      <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 border-t border-slate-100 bg-amber-50/40" data-portal-review="pending">
        <span className="text-xs font-medium text-slate-700">¿Cómo te fue? Tu opinión ayuda a otras personas a elegir.</span>
        <a href={review.url} className="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover" data-action="rate">
          <Star size={15} /> Calificar
        </a>
      </div>
    );
  }

  const toggle = async (next: boolean) => {
    try {
      setBusy(true);
      setMessage(null);
      const res = await api.put<{ message: string }>(`/portal/surveys/${review.id}/consent`, { consent: next });
      setShown(next);
      setMessage({ ok: true, text: res.data.message });
    } catch (err) {
      setMessage({ ok: false, text: apiError(err, 'No se pudo cambiar.') });
    } finally {
      setBusy(false);
    }
  };

  const upload = async (file: File | undefined) => {
    if (fileRef.current) fileRef.current.value = '';
    if (!file) return;
    const problem = reviewPhotoProblem(file);
    if (problem) {
      setMessage({ ok: false, text: problem });
      return;
    }
    try {
      setBusy(true);
      setMessage(null);
      const body = new FormData();
      body.append('photo', file);
      const res = await api.post<{ message: string }>(`/portal/surveys/${review.id}/photo`, body, { headers: { 'Content-Type': 'multipart/form-data' } });
      setHasPhoto(true);
      setVersion((v) => v + 1);
      setMessage({ ok: true, text: res.data.message });
    } catch (err) {
      setMessage({ ok: false, text: apiError(err, 'No se pudo subir la foto.') });
    } finally {
      setBusy(false);
    }
  };

  const removePhoto = async () => {
    try {
      setBusy(true);
      setMessage(null);
      const res = await api.delete<{ message: string }>(`/portal/surveys/${review.id}/photo`);
      setHasPhoto(false);
      setPreview('');
      setMessage({ ok: true, text: res.data.message });
    } catch (err) {
      setMessage({ ok: false, text: apiError(err, 'No se pudo quitar la foto.') });
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="px-4 py-3 border-t border-slate-100 bg-slate-50/60 space-y-2" data-portal-review="answered">
      <div className="flex flex-wrap items-center gap-2">
        <span className="text-xs font-bold text-brand-ink">Tu reseña</span>
        {review.stars !== null && <Stars value={review.stars} />}
      </div>
      {review.comment && <p className="text-sm text-slate-700 whitespace-pre-line">{review.comment}</p>}
      {review.comment && (hasPhoto || shown) && (
        <div className="flex flex-wrap items-center gap-3" data-portal-review-photo={hasPhoto ? 'yes' : 'no'}>
          <input ref={fileRef} type="file" accept={REVIEW_PHOTO_ACCEPT} className="hidden" onChange={(e) => upload(e.target.files?.[0])} data-portal-review-photo-input />
          {hasPhoto && (
            <span className="w-20 h-20 shrink-0 rounded-xl overflow-hidden bg-slate-200 flex items-center justify-center">
              {preview ? <img src={preview} alt="Foto de tu reseña" className="w-full h-full object-cover" /> : <Loader2 size={16} className="animate-spin text-slate-500" />}
            </span>
          )}
          <div className="flex flex-wrap gap-2">
            {shown && (
              <button type="button" disabled={busy} onClick={() => fileRef.current?.click()} data-action="review-photo-pick" className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold border border-slate-200 bg-white text-slate-700 rounded-lg hover:border-brand hover:text-brand disabled:opacity-50 cursor-pointer">
                <ImagePlus size={14} /> {hasPhoto ? 'Cambiar foto' : 'Agregar una foto'}
              </button>
            )}
            {hasPhoto && (
              <button type="button" disabled={busy} onClick={removePhoto} data-action="review-photo-remove" className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold border border-slate-200 bg-white text-slate-700 rounded-lg hover:border-rose-300 hover:text-rose-700 disabled:opacity-50 cursor-pointer">
                <Trash2 size={14} /> Quitar foto
              </button>
            )}
          </div>
          {hasPhoto && review.photo_hidden && <p className="basis-full text-xs text-amber-800" data-portal-review-photo-hidden>CitasPro360 ocultó esta foto en la ficha. Tu comentario sigue visible.</p>}
        </div>
      )}
      {review.reply && (
        <div className="rounded-xl bg-white border border-slate-200 px-3 py-2" data-portal-review-reply>
          <p className="text-xs font-bold text-brand-ink">Respuesta del negocio</p>
          <p className="text-sm text-slate-700 whitespace-pre-line">{review.reply}</p>
        </div>
      )}
      <div className="flex items-start gap-3 pt-1" data-portal-review-consent>
        <Switch checked={shown} disabled={busy} onChange={toggle} label="Mostrar mi reseña en la ficha del negocio" />
        <span className="text-xs text-slate-600">
          Mostrar mi reseña en la ficha del negocio
          <span className="block text-slate-600">Se ve con tu nombre y la inicial de tu apellido. Puedes quitarla cuando quieras.</span>
        </span>
      </div>
      {message && <p className={`text-xs font-medium ${message.ok ? 'text-emerald-700' : 'text-red-600'}`}>{message.text}</p>}
    </div>
  );
}
