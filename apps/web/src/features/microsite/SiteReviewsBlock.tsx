'use client';

import { useState } from 'react';
import { Loader2, Star } from 'lucide-react';
import { api } from '@/lib/axios';
import TurnstileBox from '@/app/components/common/TurnstileBox';
import { portalError } from '@/features/portal/portal';
import type { SiteReview, SiteReviews, SiteReviewsPage } from './types';
import { agoText } from './when';

export function SiteStars({ value, className = 'text-amber-400', size = 14 }: { value: number; className?: string; size?: number }) {
  return (
    <span className="inline-flex" role="img" aria-label={`${value} de 5 estrellas`}>
      {[1, 2, 3, 4, 5].map((n) => <Star key={n} size={size} className={n <= Math.round(value) ? `${className} fill-current` : `${className} opacity-40`} aria-hidden="true" />)}
    </span>
  );
}

function AskLink({ slug, captchaKey }: { slug: string; captchaKey: string | null }) {
  const [contact, setContact] = useState('');
  const [token, setToken] = useState('');
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');

  const send = async (event: React.FormEvent) => {
    event.preventDefault();
    if (busy) return;
    setBusy(true);
    setError('');
    try {
      const res = await api.post<{ message: string }>(`/public/booking/${slug}/review-link`, { contact, turnstile_token: token });
      setMessage(res.data.message);
    } catch (err) {
      setError(portalError(err, 'No se pudo enviar. Inténtalo otra vez.'));
    } finally {
      setBusy(false);
    }
  };

  if (message) return <p role="status" className="rounded-2xl bg-brand-tint p-4 text-sm text-ink" data-ask-review-done>{message}</p>;

  return (
    <form onSubmit={send} className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4 sm:p-5" data-ask-review>
      <p className="text-sm text-ink-soft">Comentan las personas que se atendieron aquí. Escribe el celular o el correo con el que reservaste y te enviaremos un enlace.</p>
      <div className="flex flex-col gap-2 @xl:flex-row">
        <label className="flex-1">
          <span className="sr-only">Tu celular o correo</span>
          <input value={contact} onChange={(e) => setContact(e.target.value)} required maxLength={120} autoComplete="email" placeholder="Tu celular o correo" className="w-full rounded-xl border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-ink" />
        </label>
        <button type="submit" disabled={busy} className="inline-flex cursor-pointer items-center justify-center gap-2 rounded-xl bg-cta px-4 py-2.5 text-sm font-bold text-cta-on hover:bg-cta-hover disabled:opacity-60">
          {busy && <Loader2 size={15} className="animate-spin" />} Enviarme el enlace
        </button>
      </div>
      {captchaKey && <TurnstileBox siteKey={captchaKey} onToken={setToken} />}
      {error && <p role="alert" className="text-sm font-semibold text-red-700">{error}</p>}
    </form>
  );
}

export default function SiteReviewsBlock({ reviews, company, slug, canAsk, captchaKey, preview = false }: { reviews: SiteReviews | null; company: string; slug: string; canAsk: boolean; captchaKey: string | null; preview?: boolean }) {
  const [items, setItems] = useState<SiteReview[]>(reviews?.items ?? []);
  const [cursor, setCursor] = useState<string | null>(reviews?.next_cursor ?? null);
  const [filter, setFilter] = useState<number | null>(null);
  const [asking, setAsking] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const load = async (stars: number | null, from: string | null) => {
    if (preview || busy) return;
    setBusy(true);
    setError('');
    try {
      const res = await api.get<SiteReviewsPage>(`/public/booking/${slug}/reviews`, { params: { ...(stars ? { stars } : {}), ...(from ? { cursor: from } : {}) } });
      setItems((current) => (from ? [...current, ...res.data.items] : res.data.items));
      setCursor(res.data.next_cursor);
      setFilter(stars);
    } catch (err) {
      setError(portalError(err, 'No se pudieron cargar los comentarios.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h2 className="text-2xl font-black tracking-tight text-brand-ink @3xl:text-3xl">Lo que dicen de nosotros</h2>
        {canAsk && (
          <button type="button" disabled={preview} aria-expanded={asking} onClick={() => setAsking((value) => !value)} className="cursor-pointer rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-bold text-brand-ink hover:border-brand-accent" data-ask-review-open>Dejar un comentario</button>
        )}
      </div>

      {asking && <AskLink slug={slug} captchaKey={captchaKey} />}

      {reviews && reviews.average !== null && (
        <div className="flex max-w-xl flex-wrap items-center gap-x-6 gap-y-3" data-site-rating>
          <div>
            <p className="text-5xl font-black text-brand-ink">{reviews.average.toFixed(1)}</p>
            <SiteStars value={reviews.average} />
          </div>
          <ul className="min-w-56 flex-1 space-y-1">
            {reviews.stars.map((row) => (
              <li key={row.stars}>
                <button
                  type="button"
                  disabled={row.count === 0 || preview}
                  aria-pressed={filter === row.stars}
                  aria-label={`Ver comentarios de ${row.stars} ${row.stars === 1 ? 'estrella' : 'estrellas'}: ${row.count}`}
                  onClick={() => load(filter === row.stars ? null : row.stars, null)}
                  className={`flex w-full items-center gap-2.5 rounded-lg px-1.5 py-0.5 text-sm text-ink-soft enabled:cursor-pointer enabled:hover:bg-brand-tint ${filter === row.stars ? 'bg-brand-tint font-bold' : ''}`}
                  data-site-stars={row.stars}
                >
                  <span className="w-3">{row.stars}</span>
                  <span className="h-2 flex-1 overflow-hidden rounded-full bg-slate-200"><span className="block h-full rounded-full bg-amber-400" style={{ width: `${reviews.comments ? (row.count * 100) / reviews.comments : 0}%` }} /></span>
                  <span className="w-6 text-right">{row.count}</span>
                </button>
              </li>
            ))}
          </ul>
          <p className="w-full text-xs text-ink-soft" data-site-consent-note>De {reviews.ratings} {reviews.ratings === 1 ? 'persona que calificó' : 'personas que calificaron'}, {reviews.comments} {reviews.comments === 1 ? 'permitió' : 'permitieron'} publicar su comentario. Se muestran todos.</p>
        </div>
      )}

      {filter && <p className="text-sm text-ink-soft">Ves los de {filter} {filter === 1 ? 'estrella' : 'estrellas'}. <button type="button" onClick={() => load(null, null)} className="cursor-pointer font-bold text-brand-ink underline">Ver todos</button></p>}
      {error && <p role="alert" className="text-sm font-semibold text-red-700">{error}</p>}

      {items.length > 0 && (
        <div className="gap-x-10 @3xl:columns-2" data-site-reviews>
          {items.map((item) => (
            <figure key={item.id} className="break-inside-avoid space-y-1.5 border-t border-slate-200 py-4 text-sm">
              <figcaption className="flex items-baseline justify-between gap-3">
                <b className="text-ink">{item.author}</b>
                <time dateTime={item.date} className="text-xs text-ink-soft" suppressHydrationWarning>{agoText(item.date)}</time>
              </figcaption>
              <p className="flex flex-wrap items-center gap-1.5 text-ink-soft"><SiteStars value={item.stars} /> {item.service}</p>
              <blockquote className="whitespace-pre-line break-words text-ink">{item.comment}</blockquote>
              {item.photo && <img src={item.photo} alt={`Foto que compartió ${item.author}`} loading="lazy" className="max-h-56 rounded-xl object-cover" />}
              {item.reply && <p className="whitespace-pre-line break-words rounded-xl bg-brand-tint p-3 text-ink"><b>{company}:</b> {item.reply}</p>}
            </figure>
          ))}
        </div>
      )}

      {cursor && !preview && (
        <button type="button" disabled={busy} onClick={() => load(filter, cursor)} className="inline-flex cursor-pointer items-center gap-2 rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-bold text-brand-ink hover:border-brand-accent disabled:opacity-60" data-site-more-reviews>
          {busy && <Loader2 size={15} className="animate-spin" />} Ver más comentarios
        </button>
      )}
    </div>
  );
}
