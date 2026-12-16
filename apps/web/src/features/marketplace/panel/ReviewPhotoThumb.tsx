'use client';

import { useEffect, useState } from 'react';
import { ImageOff, Loader2 } from 'lucide-react';
import { api } from '@/lib/axios';

export default function ReviewPhotoThumb({ url, alt, dimmed = false }: { url: string; alt: string; dimmed?: boolean }) {
  const [src, setSrc] = useState('');
  const [failed, setFailed] = useState(false);
  const [open, setOpen] = useState(false);

  useEffect(() => {
    let alive = true;
    let made = '';
    api.get<Blob>(url, { responseType: 'blob' })
      .then((res) => {
        if (!alive) return;
        made = URL.createObjectURL(res.data);
        setSrc(made);
      })
      .catch(() => { if (alive) setFailed(true); });
    return () => {
      alive = false;
      if (made) URL.revokeObjectURL(made);
    };
  }, [url]);

  useEffect(() => {
    if (!open) return;
    const close = (event: KeyboardEvent) => { if (event.key === 'Escape') setOpen(false); };
    window.addEventListener('keydown', close);
    return () => window.removeEventListener('keydown', close);
  }, [open]);

  return (
    <>
      <button type="button" disabled={!src} onClick={() => setOpen(true)} aria-label={`Ver ${alt} en grande`} data-review-photo-thumb
        className={`relative h-20 w-20 shrink-0 overflow-hidden rounded-xl border border-slate-200 bg-slate-100 flex items-center justify-center ${src ? 'cursor-zoom-in' : ''} ${dimmed ? 'opacity-60' : ''}`}>
        {src ? <img src={src} alt={alt} className="h-full w-full object-cover" /> : failed ? <ImageOff size={18} className="text-slate-500" /> : <Loader2 size={16} className="animate-spin text-slate-500" />}
      </button>
      {open && src && (
        <div role="dialog" aria-modal="true" aria-label={alt} className="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/80 p-4" onClick={() => setOpen(false)}>
          <button type="button" onClick={() => setOpen(false)} aria-label="Cerrar" className="absolute right-4 top-4 grid h-10 w-10 place-items-center rounded-full bg-white text-slate-800 shadow cursor-pointer">×</button>
          <img src={src} alt={alt} className="max-h-[85vh] max-w-full rounded-xl object-contain" onClick={(event) => event.stopPropagation()} />
        </div>
      )}
    </>
  );
}
