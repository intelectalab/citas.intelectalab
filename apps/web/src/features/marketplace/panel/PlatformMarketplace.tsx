'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { Flag, Loader2, RefreshCw, Store, TriangleAlert } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import Badge from '@/app/components/common/Badge';
import Switch from '@/app/components/common/Switch';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import { Pager, usePaged } from '@/app/components/common/Pager';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import Stars from './Stars';
import ReviewPhotoThumb from './ReviewPhotoThumb';
import { shortDate, type PlatformListing, type PlatformMarketplaceData, type PlatformReport } from './types';

const cardClass = 'bg-white rounded-3xl border border-slate-200/80 shadow-xs p-5 sm:p-6 space-y-4';

const LISTING_STATUS: Record<string, { label: string; tone: string }> = {
  published: { label: 'Publicada', tone: 'bg-emerald-50 text-emerald-700' },
  suspended: { label: 'Suspendida', tone: 'bg-rose-50 text-rose-700' },
  hidden: { label: 'No visible', tone: 'bg-slate-100 text-slate-600' },
};

const REPORT_STATUS: Record<PlatformReport['status'], { label: string; tone: string }> = {
  open: { label: 'Abierto', tone: 'bg-amber-50 text-amber-800' },
  resolved: { label: 'Resuelto', tone: 'bg-emerald-50 text-emerald-700' },
  dismissed: { label: 'Descartado', tone: 'bg-slate-100 text-slate-600' },
};

type Action =
  | { kind: 'suspend'; listing: PlatformListing }
  | { kind: 'hide' | 'hide-photo'; report: PlatformReport }
  | { kind: 'resolve' | 'dismiss'; report: PlatformReport };

function Bar({ value, total, label, data }: { value: number; total: number; label: string; data: string }) {
  const percent = total > 0 ? Math.min(100, Math.round((value / total) * 100)) : 0;

  return (
    <div className="space-y-1" data-progress={data}>
      <div className="flex items-center justify-between gap-3 text-sm">
        <span className="font-semibold text-slate-700">{label}</span>
        <span className="font-bold text-brand-ink tabular-nums">{value} de {total}</span>
      </div>
      <div className="h-2 rounded-full bg-slate-100 overflow-hidden">
        <div className={`h-full rounded-full ${percent >= 100 ? 'bg-emerald-500' : 'bg-[var(--brand-link)]'}`} style={{ width: `${percent}%` }} />
      </div>
    </div>
  );
}

export default function PlatformMarketplace() {
  const { user } = useAuth();
  const isAdmin = Boolean(user?.is_saas_admin);
  const [data, setData] = useState<PlatformMarketplaceData | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState('');
  const [action, setAction] = useState<Action | null>(null);
  const [text, setText] = useState('');
  const [actionError, setActionError] = useState('');
  const [opening, setOpening] = useState(false);
  const listings = usePaged(data?.listings ?? []);
  const reports = usePaged(data?.reports ?? []);

  const load = useCallback(() => {
    api.get<PlatformMarketplaceData>('/admin/marketplace')
      .then((res) => setData(res.data))
      .catch((err) => setError(apiError(err, 'No se pudo cargar el marketplace.')));
  }, []);

  useEffect(() => { load(); }, [load]);

  const run = async (key: string, call: () => Promise<{ data: { message?: string } }>, fallback: string, inDrawer = false) => {
    try {
      setBusy(key);
      setError('');
      setNotice('');
      setActionError('');
      const res = await call();
      setNotice(res.data.message ?? 'Listo.');
      setAction(null);
      setOpening(false);
      load();
    } catch (err) {
      if (inDrawer) setActionError(apiError(err, fallback));
      else setError(apiError(err, fallback));
    } finally {
      setBusy('');
    }
  };

  const setSearch = (open: boolean) => run('search', () => api.put('/admin/marketplace/search', { open }), 'No se pudo cambiar el buscador.', open);

  const openAction = (next: Action) => {
    setAction(next);
    setText('');
    setActionError('');
  };

  const confirmAction = () => {
    if (!action) return;
    if (action.kind === 'suspend') {
      run('action', () => api.put(`/admin/marketplace/listings/${action.listing.tenant_id}/suspend`, { suspended: true, reason: text.trim() }), 'No se pudo suspender.', true);
    } else if (action.kind === 'hide' && action.report.review) {
      run('action', () => api.put(`/admin/marketplace/reviews/${action.report.review!.id}/hide`, { hidden: true, reason: text.trim() }), 'No se pudo ocultar la reseña.', true);
    } else if (action.kind === 'hide-photo' && action.report.review) {
      run('action', () => api.put(`/admin/marketplace/reviews/${action.report.review!.id}/photo`, { hidden: true, reason: text.trim() }), 'No se pudo ocultar la foto.', true);
    } else if (action.kind === 'resolve' || action.kind === 'dismiss') {
      run('action', () => api.put(`/admin/marketplace/reports/${action.report.id}`, { status: action.kind === 'resolve' ? 'resolved' : 'dismissed', resolution: text.trim() || null }), 'No se pudo actualizar el reporte.', true);
    }
  };

  if (!data) {
    return (
      <div className="space-y-5 pb-10 font-sans" data-platform-marketplace>
        <h1 className="flex items-center gap-2.5 text-2xl font-black text-brand-ink tracking-tight"><Store className="w-6 h-6 text-brand-accent" /> Marketplace</h1>
        {error ? <ErrorAlert message={error} /> : <p className="flex items-center gap-2 text-sm text-slate-500"><Loader2 size={15} className="animate-spin" /> Cargando...</p>}
      </div>
    );
  }

  const { progress } = data;
  const openCount = data.reports.filter((r) => r.status === 'open').length;
  const drawerTitle = action?.kind === 'suspend' ? `Suspender la ficha de ${action.listing.name}` : action?.kind === 'hide' ? 'Ocultar reseña' : action?.kind === 'hide-photo' ? 'Ocultar la foto de la reseña' : action?.kind === 'resolve' ? 'Resolver reporte' : 'Descartar reporte';
  const needsText = action?.kind === 'suspend' || action?.kind === 'hide' || action?.kind === 'hide-photo';

  return (
    <div className="space-y-5 pb-10 font-sans" data-platform-marketplace>
      <div>
        <h1 className="flex items-center gap-2.5 text-2xl font-black text-brand-ink tracking-tight"><Store className="w-6 h-6 text-brand-accent" /> Marketplace</h1>
        <p className="text-sm text-slate-500 font-medium">Las fichas públicas de los negocios que se sumaron, los reportes de reseñas y fichas, y el interruptor del buscador.</p>
      </div>

      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />
      {!isAdmin && <p className="text-xs text-slate-600 bg-slate-50 border border-slate-200 rounded-xl px-4 py-3">Puedes ver esta página, pero solo un administrador de la plataforma puede hacer cambios.</p>}

      <section className={cardClass} data-marketplace-search>
        <div className="flex items-start justify-between gap-3">
          <div>
            <p className="text-sm font-bold text-brand-ink">Buscador abierto al público</p>
            <p className="text-xs text-slate-500">
              {data.search_open
                ? 'Abierto: cualquiera puede buscar negocios por rubro, distrito y día en /buscar.'
                : 'Cerrado: las fichas se ven en Google y por su enlace, pero /buscar todavía no existe para el público.'}
            </p>
          </div>
          <span data-marketplace-search-switch>
            <Switch label="Buscador abierto al público" checked={data.search_open} disabled={!isAdmin || busy !== ''} onChange={(on) => { if (on && !progress.reached) setOpening(true); else setSearch(on); }} />
          </span>
        </div>

        <div className="space-y-3 pt-3 border-t border-slate-100">
          <p className="text-xs text-slate-600">
            Meta para abrirlo: {progress.needed} negocios publicados en {progress.zone} ({progress.districts.length} distritos) y al menos {progress.groups_needed} rubros con {progress.per_group} o más. Así quien busca encuentra opciones de verdad.
          </p>
          <Bar label={`Negocios en ${progress.zone}`} value={progress.listings} total={progress.needed} data="listings" />
          <Bar label={`Rubros con ${progress.per_group} o más`} value={progress.groups_ready} total={progress.groups_needed} data="groups" />
          {progress.groups.length > 0 && (
            <ul className="flex flex-wrap gap-1.5" data-progress-groups>
              {progress.groups.map((group) => (
                <li key={group.name} className={`px-2.5 py-1 rounded-full text-xs font-semibold ${group.total >= progress.per_group ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'}`}>{group.name}: {group.total}</li>
              ))}
            </ul>
          )}
          {progress.reached
            ? <p className="text-xs font-semibold text-emerald-700" data-progress-reached>Meta alcanzada: ya se puede abrir el buscador.</p>
            : data.search_open && <p className="text-xs font-semibold text-amber-800" data-progress-early>El buscador está abierto antes de llegar a la meta.</p>}
        </div>
      </section>

      <section className={cardClass} data-marketplace-reports>
        <div className="flex items-center justify-between gap-3">
          <h2 className="flex items-center gap-2 text-sm font-bold text-brand-ink"><Flag className="w-4 h-4 text-brand-accent" /> Reportes</h2>
          <span className="text-xs font-semibold text-slate-600">{openCount} {openCount === 1 ? 'abierto' : 'abiertos'}</span>
        </div>
        {data.reports.length === 0 ? (
          <p className="text-sm text-slate-500">No hay reportes.</p>
        ) : (
          <>
            <ul className="divide-y divide-slate-100 border border-slate-200 rounded-2xl">
              {reports.rows.map((report) => (
                <li key={report.id} className="p-4 space-y-2" data-report={report.id} data-report-status={report.status}>
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="min-w-0">
                      <span className="block text-sm font-bold text-slate-800">{report.reason}</span>
                      <span className="block text-xs text-slate-500">{report.listing} · {report.origin === 'business' ? 'lo reportó el negocio' : 'lo reportó alguien del público'} · {shortDate(report.created_at)}</span>
                    </span>
                    <Badge tone={REPORT_STATUS[report.status].tone} bold nowrap>{REPORT_STATUS[report.status].label}</Badge>
                  </div>
                  {report.detail && <p className="text-sm text-slate-700 whitespace-pre-line">{report.detail}</p>}
                  {report.review && (
                    <blockquote className="rounded-xl bg-slate-50 border border-slate-200 px-3 py-2 space-y-1" data-report-review>
                      <span className="flex flex-wrap items-center gap-2 text-xs">
                        <Stars value={report.review.stars} size={12} />
                        <span className="font-semibold text-slate-700">{report.review.author}</span>
                        {report.review.hidden && <Badge tone="bg-rose-50 text-rose-700" bold>Oculta</Badge>}
                      </span>
                      {report.review.comment && <p className="text-sm text-slate-700 italic">«{report.review.comment}»</p>}
                      {report.review.reply && <p className="text-xs text-slate-600">Respuesta del negocio: {report.review.reply}</p>}
                      {report.review.photo && (
                        <span className="flex items-end gap-2 pt-1" data-report-review-photo>
                          <ReviewPhotoThumb url={report.review.photo} alt={`la foto de ${report.review.author}`} dimmed={report.review.photo_hidden} />
                          {report.review.photo_hidden && <Badge tone="bg-rose-50 text-rose-700" bold>Foto oculta</Badge>}
                        </span>
                      )}
                    </blockquote>
                  )}
                  {report.resolution && <p className="text-xs text-slate-600">Resolución: {report.resolution}</p>}
                  {isAdmin && (
                    <div className="flex flex-wrap gap-2 pt-1">
                      {report.review && (report.review.hidden ? (
                        <button type="button" disabled={busy !== ''} onClick={() => run(`show-${report.id}`, () => api.put(`/admin/marketplace/reviews/${report.review!.id}/hide`, { hidden: false }), 'No se pudo mostrar la reseña.')} className="px-3 py-1.5 text-xs font-semibold text-brand-accent border border-slate-200 rounded-lg hover:bg-slate-50 disabled:opacity-50" data-review-show={report.review.id}>Mostrar reseña</button>
                      ) : (
                        <button type="button" disabled={busy !== ''} onClick={() => openAction({ kind: 'hide', report })} className="px-3 py-1.5 text-xs font-semibold text-rose-700 border border-rose-200 rounded-lg hover:bg-rose-50 disabled:opacity-50" data-review-hide={report.review.id}>Ocultar reseña</button>
                      ))}
                      {report.review?.photo && (report.review.photo_hidden ? (
                        <button type="button" disabled={busy !== ''} onClick={() => run(`photo-${report.id}`, () => api.put(`/admin/marketplace/reviews/${report.review!.id}/photo`, { hidden: false }), 'No se pudo mostrar la foto.')} className="px-3 py-1.5 text-xs font-semibold text-brand-accent border border-slate-200 rounded-lg hover:bg-slate-50 disabled:opacity-50" data-review-photo-show={report.review.id}>Mostrar foto</button>
                      ) : (
                        <button type="button" disabled={busy !== ''} onClick={() => openAction({ kind: 'hide-photo', report })} className="px-3 py-1.5 text-xs font-semibold text-rose-700 border border-rose-200 rounded-lg hover:bg-rose-50 disabled:opacity-50" data-review-photo-hide={report.review.id}>Ocultar foto</button>
                      ))}
                      {report.status === 'open' ? (
                        <>
                          <button type="button" disabled={busy !== ''} onClick={() => openAction({ kind: 'resolve', report })} className="px-3 py-1.5 text-xs font-semibold text-emerald-700 border border-emerald-200 rounded-lg hover:bg-emerald-50 disabled:opacity-50" data-report-resolve={report.id}>Resolver</button>
                          <button type="button" disabled={busy !== ''} onClick={() => openAction({ kind: 'dismiss', report })} className="px-3 py-1.5 text-xs font-semibold text-slate-600 border border-slate-200 rounded-lg hover:bg-slate-50 disabled:opacity-50" data-report-dismiss={report.id}>Descartar</button>
                        </>
                      ) : (
                        <button type="button" disabled={busy !== ''} onClick={() => run(`reopen-${report.id}`, () => api.put(`/admin/marketplace/reports/${report.id}`, { status: 'open', resolution: null }), 'No se pudo reabrir.')} className="px-3 py-1.5 text-xs font-semibold text-slate-600 border border-slate-200 rounded-lg hover:bg-slate-50 disabled:opacity-50" data-report-reopen={report.id}>Volver a abrir</button>
                      )}
                    </div>
                  )}
                </li>
              ))}
            </ul>
            {reports.pages > 1 && <Pager page={reports.page} pages={reports.pages} onChange={reports.setPage} />}
          </>
        )}
      </section>

      <section className={cardClass} data-marketplace-listings>
        <h2 className="flex items-center gap-2 text-sm font-bold text-brand-ink"><Store className="w-4 h-4 text-brand-accent" /> Fichas ({data.listings.length})</h2>
        {data.listings.length === 0 ? (
          <p className="text-sm text-slate-500">Ningún negocio se sumó todavía.</p>
        ) : (
          <>
            <ul className="divide-y divide-slate-100 border border-slate-200 rounded-2xl">
              {listings.rows.map((listing) => {
                const status = LISTING_STATUS[listing.status] ?? { label: listing.status, tone: 'bg-slate-100 text-slate-600' };
                return (
                  <li key={listing.tenant_id} className="p-4 flex flex-col lg:flex-row lg:items-center gap-3" data-listing={listing.tenant_id} data-listing-status={listing.status}>
                    <div className="min-w-0 flex-1 space-y-0.5">
                      <span className="flex flex-wrap items-center gap-2">
                        <a href={`/negocio/${listing.slug}`} target="_blank" rel="noopener noreferrer" className="text-sm font-bold text-brand-ink hover:text-brand-accent hover:underline">{listing.name}</a>
                        {listing.featured && <Badge tone="bg-amber-50 text-amber-800" bold>Destacado</Badge>}
                        <Badge tone={status.tone} bold nowrap>{status.label}</Badge>
                      </span>
                      <span className="block text-xs text-slate-500">{[listing.business_type, listing.district].filter(Boolean).join(' · ') || 'Sin rubro ni distrito'}</span>
                      <span className="flex items-center gap-2 text-xs text-slate-600">
                        {listing.rating !== null ? <><Stars value={listing.rating} size={12} /> {listing.rating.toLocaleString('es-PE')} ({listing.reviews})</> : 'Sin reseñas'}
                      </span>
                      {listing.suspended_reason && <span className="block text-xs text-rose-700">Motivo: {listing.suspended_reason}</span>}
                    </div>
                    <div className="flex flex-wrap gap-2 shrink-0">
                      <Link href={`/admin/tenants/${listing.tenant_id}`} className="px-3 py-1.5 text-xs font-semibold text-slate-600 border border-slate-200 rounded-lg hover:bg-slate-50">Empresa</Link>
                      {isAdmin && (
                        <>
                          <button type="button" disabled={busy !== ''} onClick={() => run(`refresh-${listing.tenant_id}`, () => api.post(`/admin/marketplace/listings/${listing.tenant_id}/refresh`), 'No se pudo copiar la ficha.')} className="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-semibold text-brand-accent border border-slate-200 rounded-lg hover:bg-slate-50 disabled:opacity-50" data-listing-refresh={listing.tenant_id}>
                            <RefreshCw size={12} className={busy === `refresh-${listing.tenant_id}` ? 'animate-spin' : ''} /> Volver a copiar
                          </button>
                          {listing.status === 'suspended' ? (
                            <button type="button" disabled={busy !== ''} onClick={() => run(`restore-${listing.tenant_id}`, () => api.put(`/admin/marketplace/listings/${listing.tenant_id}/suspend`, { suspended: false }), 'No se pudo volver a publicar.')} className="px-3 py-1.5 text-xs font-semibold text-emerald-700 border border-emerald-200 rounded-lg hover:bg-emerald-50 disabled:opacity-50" data-listing-restore={listing.tenant_id}>Volver a publicar</button>
                          ) : (
                            <button type="button" disabled={busy !== ''} onClick={() => openAction({ kind: 'suspend', listing })} className="px-3 py-1.5 text-xs font-semibold text-rose-700 border border-rose-200 rounded-lg hover:bg-rose-50 disabled:opacity-50" data-listing-suspend={listing.tenant_id}>Suspender</button>
                          )}
                        </>
                      )}
                    </div>
                  </li>
                );
              })}
            </ul>
            {listings.pages > 1 && <Pager page={listings.page} pages={listings.pages} onChange={listings.setPage} />}
          </>
        )}
      </section>

      <FormDrawer isOpen={action !== null} onClose={() => setAction(null)} title={drawerTitle} icon={<Flag size={18} />}>
        {action && (
          <div className="space-y-4" data-marketplace-action={action.kind}>
            <p className="text-sm text-slate-600">
              {action.kind === 'suspend'
                ? 'La ficha deja de verse para el público. El negocio recibe un aviso con el motivo, así que escríbelo claro y con respeto. Ej. «Las fotos muestran a clientes sin su permiso. Cámbialas y escríbenos».'
                : action.kind === 'hide'
                  ? 'La reseña deja de verse en la ficha. El negocio ve que la ocultó la plataforma y el motivo.'
                  : action.kind === 'hide-photo'
                  ? 'Solo la foto deja de verse en la ficha; el comentario y las estrellas siguen. El negocio y el cliente ven que la ocultó la plataforma.'
                  : action.kind === 'resolve'
                    ? 'Marca el reporte como atendido. Puedes anotar qué se hizo.'
                    : 'El reporte no procede y se cierra sin cambios. Puedes anotar por qué.'}
            </p>
            <label className="block">
              <span className={labelClass}>{needsText ? 'Motivo' : 'Nota (opcional)'}</span>
              <textarea rows={4} maxLength={needsText ? (action.kind === 'suspend' ? 500 : 300) : 300} className={inputClass} value={text} onChange={(e) => setText(e.target.value)} data-marketplace-action-text />
            </label>
            <ErrorAlert message={actionError} />
            <DrawerFooter look="modern" onCancel={() => setAction(null)} onSubmit={confirmAction} saving={busy === 'action'} disabled={needsText && !text.trim()} submitLabel={action.kind === 'suspend' ? 'Suspender y avisar' : action.kind === 'hide' ? 'Ocultar reseña' : action.kind === 'hide-photo' ? 'Ocultar foto' : action.kind === 'resolve' ? 'Resolver' : 'Descartar'} submitData={{ 'data-marketplace-action-confirm': true }} />
          </div>
        )}
      </FormDrawer>

      <FormDrawer isOpen={opening} onClose={() => setOpening(false)} title="Abrir el buscador antes de la meta" icon={<TriangleAlert size={18} />}>
        <div className="space-y-4" data-marketplace-open-early>
          <p className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3">
            Todavía hay {progress.listings} de {progress.needed} negocios y {progress.groups_ready} de {progress.groups_needed} rubros con suficientes fichas. Si abres ahora, quien busque puede encontrar pocas opciones o ninguna en su distrito y no volver.
          </p>
          <ErrorAlert message={actionError} />
          <DrawerFooter look="modern" onCancel={() => setOpening(false)} onSubmit={() => setSearch(true)} saving={busy === 'search'} savingLabel="Abriendo..." submitLabel="Abrir de todas formas" submitData={{ 'data-marketplace-open-confirm': true }} />
        </div>
      </FormDrawer>
    </div>
  );
}
