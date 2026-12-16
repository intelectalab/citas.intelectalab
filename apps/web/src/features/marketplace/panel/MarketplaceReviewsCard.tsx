'use client';

import { useCallback, useEffect, useState } from 'react';
import { Flag, Loader2, MessageSquareHeart, Reply } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import Button from '@/app/components/common/Button';
import Badge from '@/app/components/common/Badge';
import Select from '@/app/components/common/Select';
import SectionTitle from '@/app/components/common/SectionTitle';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import { Pager, usePaged } from '@/app/components/common/Pager';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import Stars from './Stars';
import ReviewPhotoThumb from './ReviewPhotoThumb';
import { shortDate, type MarketplaceReview, type MarketplaceReviews } from './types';

const cardClass = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs p-6 space-y-4';

export default function MarketplaceReviewsCard({ published }: { published: boolean }) {
  const { can } = useAuth();
  const canReply = can('marketplace.reply');
  const [data, setData] = useState<MarketplaceReviews | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [editing, setEditing] = useState<string | null>(null);
  const [replyText, setReplyText] = useState('');
  const [busy, setBusy] = useState('');
  const [reporting, setReporting] = useState<MarketplaceReview | null>(null);
  const [report, setReport] = useState({ reason: '', detail: '' });
  const [reportError, setReportError] = useState('');
  const { rows, page, pages, setPage } = usePaged(data?.items ?? []);

  const load = useCallback(() => {
    api.get<MarketplaceReviews>('/marketplace/reviews')
      .then((res) => setData(res.data))
      .catch((err) => setError(apiError(err, 'No se pudieron cargar las reseñas.')));
  }, []);

  useEffect(() => { load(); }, [load]);

  const saveReply = async (review: MarketplaceReview, text: string) => {
    try {
      setBusy(`reply-${review.id}`);
      setError('');
      setNotice('');
      const res = await api.put<{ message: string }>(`/marketplace/reviews/${review.id}/reply`, { reply: text });
      setNotice(res.data.message);
      setEditing(null);
      load();
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar la respuesta.'));
    } finally {
      setBusy('');
    }
  };

  const sendReport = async () => {
    if (!reporting) return;
    try {
      setBusy('report');
      setReportError('');
      const res = await api.post<{ message: string }>(`/marketplace/reviews/${reporting.id}/report`, report);
      setNotice(res.data.message);
      setReporting(null);
      load();
    } catch (err) {
      setReportError(apiError(err, 'No se pudo enviar el reporte.'));
    } finally {
      setBusy('');
    }
  };

  const stateOf = (review: MarketplaceReview) => {
    if (review.hidden) return { tone: 'bg-rose-50 text-rose-700', text: 'Oculta por la plataforma' };
    if (review.shown) return { tone: 'bg-emerald-50 text-emerald-700', text: 'Se muestra en tu ficha' };
    return { tone: 'bg-slate-100 text-slate-600', text: published ? 'Aparece en unos minutos' : 'No se muestra: tu ficha no está publicada' };
  };

  return (
    <section className={cardClass} data-card="marketplace-reviews">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <SectionTitle><MessageSquareHeart className="w-4 h-4 text-brand-accent" /> Reseñas</SectionTitle>
          <p className="text-xs text-slate-500 font-medium mt-1">
            Salen de la encuesta que recibe el cliente después de una cita atendida, y solo si aceptó que se muestre. En tu ficha aparece su nombre y la inicial del apellido, por ejemplo «Lucía M.».
          </p>
        </div>
        {data && data.count > 0 && data.rating !== null && (
          <span className="flex items-center gap-2 text-sm font-bold text-brand-ink" data-marketplace-rating>
            <Stars value={data.rating} /> {data.rating.toLocaleString('es-PE')} · {data.count} {data.count === 1 ? 'reseña' : 'reseñas'}
          </span>
        )}
      </div>

      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />

      {!data ? (
        !error && <p className="flex items-center gap-2 text-sm text-slate-500"><Loader2 size={15} className="animate-spin" /> Cargando...</p>
      ) : data.items.length === 0 ? (
        <p className="text-sm text-slate-500">Todavía no hay reseñas con permiso para mostrarse. Llegan solas cuando tus clientes responden la encuesta.</p>
      ) : (
        <>
          <ul className="divide-y divide-slate-100 border border-slate-200 rounded-2xl">
            {rows.map((review) => {
              const state = stateOf(review);
              return (
                <li key={review.id} className="p-4 space-y-2" data-marketplace-review={review.id}>
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="flex flex-wrap items-center gap-2">
                      <Stars value={review.stars} />
                      <span className="text-sm font-bold text-slate-800">{review.author}</span>
                      <span className="text-xs text-slate-500">{[review.service, shortDate(review.reviewed_at)].filter(Boolean).join(' · ')}</span>
                    </span>
                    <span className="flex flex-wrap gap-1.5">
                      {review.reported && <Badge tone="bg-amber-50 text-amber-800" bold data-review-reported>Reportada</Badge>}
                      <Badge tone={state.tone} bold data-review-state>{state.text}</Badge>
                    </span>
                  </div>
                  {review.comment && <p className="text-sm text-slate-700 whitespace-pre-line">{review.comment}</p>}
                  {review.hidden?.reason && <p className="text-xs text-rose-700" data-review-hidden-reason>Motivo: {review.hidden.reason}</p>}
                  {review.photo && (
                    <div className="flex items-end gap-3" data-review-photo>
                      <ReviewPhotoThumb url={review.photo} alt={`la foto de ${review.author}`} dimmed={review.photo_hidden} />
                      {review.photo_hidden && <p className="text-xs text-rose-700" data-review-photo-hidden>La plataforma ocultó esta foto en tu ficha. El comentario sigue visible.</p>}
                    </div>
                  )}

                  {editing === review.id ? (
                    <div className="space-y-2" data-review-reply-form={review.id}>
                      <textarea rows={3} maxLength={600} aria-label="Tu respuesta" value={replyText} onChange={(e) => setReplyText(e.target.value)} className={inputClass} placeholder="Ej. ¡Gracias, Lucía! Nos alegra que te haya gustado. Te esperamos pronto." />
                      <p className="text-xs text-slate-500">Tu respuesta se ve debajo de la reseña, en tu ficha. Déjala vacía y guarda para quitarla.</p>
                      <div className="flex flex-wrap justify-end gap-2">
                        <Button variant="secondary" type="button" onClick={() => setEditing(null)}>Cancelar</Button>
                        <Button variant="primary" type="button" disabled={busy !== ''} onClick={() => saveReply(review, replyText)} data-review-reply-save={review.id}>
                          {busy === `reply-${review.id}` ? 'Guardando...' : 'Guardar respuesta'}
                        </Button>
                      </div>
                    </div>
                  ) : review.reply ? (
                    <div className="rounded-xl bg-slate-50 border border-slate-200 px-3 py-2" data-review-reply>
                      <p className="text-xs font-bold text-brand-ink">Tu respuesta{review.replied_at ? ` · ${shortDate(review.replied_at)}` : ''}</p>
                      <p className="text-sm text-slate-700 whitespace-pre-line">{review.reply}</p>
                    </div>
                  ) : null}

                  {canReply && editing !== review.id && (
                    <div className="flex flex-wrap gap-3 pt-1">
                      <button type="button" onClick={() => { setEditing(review.id); setReplyText(review.reply ?? ''); }} className="inline-flex items-center gap-1 text-xs font-semibold text-brand-accent hover:text-brand-ink" data-review-reply-open={review.id}>
                        <Reply size={13} /> {review.reply ? 'Editar respuesta' : 'Responder'}
                      </button>
                      {!review.reported && (
                        <button type="button" onClick={() => { setReporting(review); setReport({ reason: '', detail: '' }); setReportError(''); }} className="inline-flex items-center gap-1 text-xs font-semibold text-slate-600 hover:text-rose-700" data-review-report-open={review.id}>
                          <Flag size={13} /> Reportar
                        </button>
                      )}
                    </div>
                  )}
                </li>
              );
            })}
          </ul>
          {pages > 1 && <Pager page={page} pages={pages} onChange={setPage} />}
        </>
      )}

      <FormDrawer isOpen={reporting !== null} onClose={() => setReporting(null)} title="Reportar reseña" subtitle={reporting ? `De ${reporting.author}` : undefined} icon={<Flag size={18} />}>
        {reporting && (
          <div className="space-y-4" data-review-report-form>
            <p className="text-sm text-slate-600">
              El equipo de CitasPro360 revisa la reseña y decide si la oculta. Tú no puedes borrarla: así quien lee tu ficha confía en que las reseñas son reales. Te avisamos cuando se revise.
            </p>
            {reporting.comment && <blockquote className="text-sm text-slate-700 border-l-4 border-slate-200 pl-3 italic">{reporting.comment}</blockquote>}
            <div>
              <span className={labelClass}>Motivo</span>
              <Select ariaLabel="Motivo del reporte" clearable={false} placeholder="Elige el motivo" value={report.reason} onChange={(e) => setReport({ ...report, reason: String(e.target.value) })} options={data?.reasons ?? []} />
            </div>
            <label className="block">
              <span className={labelClass}>Cuéntanos más (opcional)</span>
              <textarea rows={4} maxLength={1000} className={inputClass} value={report.detail} onChange={(e) => setReport({ ...report, detail: e.target.value })} placeholder="Ej. Esta persona nunca vino al local; no hay ninguna cita a su nombre." />
            </label>
            <ErrorAlert message={reportError} />
            <DrawerFooter look="modern" onCancel={() => setReporting(null)} onSubmit={sendReport} saving={busy === 'report'} savingLabel="Enviando..." disabled={!report.reason} submitLabel="Enviar reporte" submitData={{ 'data-review-report-send': true }} />
          </div>
        )}
      </FormDrawer>
    </section>
  );
}
