'use client';

import { useState } from 'react';
import { Flag, Loader2 } from 'lucide-react';
import { api } from '@/lib/axios';
import Select from '@/app/components/common/Select';
import Sheet from './Sheet';

export default function ReportButton({ slug, reasons, reviewId, label = 'Reportar' }: { slug: string; reasons: { value: string; label: string }[]; reviewId?: string; label?: string }) {
  const [open, setOpen] = useState(false);
  const [reason, setReason] = useState('');
  const [detail, setDetail] = useState('');
  const [website, setWebsite] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [done, setDone] = useState('');

  const close = () => {
    setOpen(false);
    if (done) { setDone(''); setReason(''); setDetail(''); }
  };

  const send = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!reason) { setError('Elige el motivo.'); return; }
    setBusy(true);
    setError('');
    try {
      const res = await api.post<{ message?: string }>(`/public/marketplace/listings/${slug}/report`, { reason, detail: detail.trim() || null, review_id: reviewId ?? null, website });
      setDone(res.data.message ?? 'Gracias. Lo revisaremos pronto.');
    } catch (err: unknown) {
      const response = (err as { response?: { status?: number; data?: { message?: string } } }).response;
      setError(response?.status === 429 ? 'Enviaste varios reportes seguidos. Espera un momento e inténtalo otra vez.' : response?.data?.message ?? 'No pudimos enviar tu reporte. Inténtalo otra vez.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <>
      <button type="button" onClick={() => setOpen(true)} className="inline-flex items-center gap-1 text-xs font-semibold text-slate-500 hover:text-rose-700 underline-offset-2 hover:underline" data-report-open={reviewId ?? 'listing'}>
        <Flag size={12} /> {label}
      </button>
      <Sheet open={open} onClose={close} title={reviewId ? 'Reportar esta reseña' : 'Reportar esta ficha'} name="report">
        {done ? (
          <div className="space-y-4" data-report-done>
            <p className="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm font-semibold text-emerald-800">{done}</p>
            <button type="button" onClick={close} className="w-full rounded-xl bg-brand px-4 py-2.5 text-sm font-bold text-white hover:bg-brand-hover">Cerrar</button>
          </div>
        ) : (
          <form onSubmit={send} className="space-y-4" data-report-form>
            <p className="text-sm text-slate-600">Cuéntanos qué está mal. El equipo de CitasPro360 lo revisa; el negocio no sabe quién lo reportó.</p>
            <Select label="Motivo" required options={reasons.map((item) => ({ value: item.value, label: item.label }))} value={reason} onChange={(e) => setReason(String(e.target.value))} placeholder="Elige el motivo" clearable={false} />
            <label className="block space-y-1.5">
              <span className="text-xs font-bold text-slate-700">Detalle (opcional)</span>
              <textarea value={detail} onChange={(e) => setDetail(e.target.value)} maxLength={1000} rows={4} placeholder="Escribe lo que viste" className="w-full rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2.5 text-sm text-slate-800 focus:border-brand-accent focus:bg-white focus:outline-hidden" />
            </label>
            <input tabIndex={-1} autoComplete="off" aria-hidden="true" name="website" value={website} onChange={(e) => setWebsite(e.target.value)} className="hidden" />
            {error && <p role="alert" className="text-xs font-semibold text-rose-700">{error}</p>}
            <button type="submit" disabled={busy} className="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-brand px-4 py-2.5 text-sm font-bold text-white hover:bg-brand-hover disabled:opacity-60" data-report-send>
              {busy && <Loader2 size={15} className="animate-spin" />} Enviar reporte
            </button>
          </form>
        )}
      </Sheet>
    </>
  );
}
