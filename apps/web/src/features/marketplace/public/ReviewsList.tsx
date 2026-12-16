'use client';

import { useEffect, useState } from 'react';
import Image from 'next/image';
import { MessageSquareReply, X } from 'lucide-react';
import { StarRow } from './Stars';
import ReportButton from './ReportButton';
import type { MarketReview } from './market';

const FIRST = 6;

const when = (iso: string) => new Date(iso).toLocaleDateString('es-PE', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'America/Lima' });

export default function ReviewsList({ reviews, slug, business, reasons }: { reviews: MarketReview[]; slug: string; business: string; reasons: { value: string; label: string }[] }) {
  const [all, setAll] = useState(false);
  const shown = all ? reviews : reviews.slice(0, FIRST);
  const [zoom, setZoom] = useState<MarketReview | null>(null);

  useEffect(() => {
    if (!zoom) return;
    const close = (event: KeyboardEvent) => { if (event.key === 'Escape') setZoom(null); };
    window.addEventListener('keydown', close);
    return () => window.removeEventListener('keydown', close);
  }, [zoom]);

  return (
    <div className="space-y-3">
      <ul className="space-y-3">
        {shown.map((review) => (
          <li key={review.id} className="rounded-2xl border border-slate-200 bg-white p-4 space-y-2" data-review={review.id}>
            <div className="flex flex-wrap items-center justify-between gap-2">
              <span className="flex items-center gap-2">
                <span className="grid h-8 w-8 place-items-center rounded-full bg-brand-tint text-xs font-black text-brand-soft-ink" aria-hidden="true">{review.author.slice(0, 1).toUpperCase()}</span>
                <span>
                  <span className="block text-sm font-bold text-slate-800">{review.author}</span>
                  <span className="block text-xs text-slate-500">{when(review.reviewed_at)}{review.service ? ` · ${review.service}` : ''}</span>
                </span>
              </span>
              <span className="inline-flex items-center gap-1"><StarRow value={review.stars} size={13} /><span className="sr-only">{review.stars} de 5 estrellas</span></span>
            </div>
            {review.comment && <p className="text-sm text-slate-700 whitespace-pre-line">{review.comment}</p>}
            {review.photo && (
              <button type="button" onClick={() => setZoom(review)} className="relative block h-24 w-24 overflow-hidden rounded-xl border border-slate-200 bg-slate-100 cursor-zoom-in" aria-label={`Ver la foto de ${review.author} en grande`} data-review-photo>
                <Image src={review.photo} alt={`Foto de ${review.author}`} fill unoptimized sizes="96px" className="object-cover" />
              </button>
            )}
            {review.reply && (
              <div className="ml-3 border-l-2 border-brand-accent/40 pl-3 space-y-0.5" data-review-reply>
                <p className="flex items-center gap-1.5 text-xs font-bold text-brand-ink"><MessageSquareReply size={13} /> Respuesta de {business}</p>
                <p className="text-sm text-slate-600 whitespace-pre-line">{review.reply}</p>
              </div>
            )}
            <div className="flex justify-end">
              <ReportButton slug={slug} reasons={reasons} reviewId={review.id} />
            </div>
          </li>
        ))}
      </ul>
      {zoom?.photo && (
        <div role="dialog" aria-modal="true" aria-label={`Foto de ${zoom.author}`} className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/80 p-4" onClick={() => setZoom(null)} data-review-photo-zoom>
          <button type="button" onClick={() => setZoom(null)} aria-label="Cerrar" className="absolute right-4 top-4 grid h-10 w-10 place-items-center rounded-full bg-white text-slate-800 shadow cursor-pointer"><X size={18} /></button>
          <div className="relative h-[80vh] w-full max-w-3xl" onClick={(event) => event.stopPropagation()}>
            <Image src={zoom.photo} alt={`Foto de ${zoom.author}`} fill unoptimized sizes="100vw" className="object-contain" />
          </div>
        </div>
      )}
      {reviews.length > FIRST && (
        <button type="button" onClick={() => setAll((value) => !value)} className="w-full rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-bold text-brand-ink hover:bg-slate-50" data-reviews-more>
          {all ? 'Ver menos reseñas' : `Ver las ${reviews.length} reseñas`}
        </button>
      )}
    </div>
  );
}
