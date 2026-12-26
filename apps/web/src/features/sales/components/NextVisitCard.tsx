'use client';

import { useEffect, useRef, useState } from 'react';
import { CalendarCheck, CalendarPlus } from 'lucide-react';
import { ErrorAlert } from '@/app/components/common/Alert';
import OfferPrice from '@/app/components/common/OfferPrice';
import { apiError, formatDate } from '@/features/appointments/appointments';
import { useAuth } from '@/hooks/useAuth';
import { api } from '@/lib/axios';
import type { VentasSchemas } from '@/types/panel';

type NextVisit = VentasSchemas['NextVisit'];
type Option = NonNullable<NextVisit['options']>[number];

const when = (local: string) => `${formatDate(local.slice(0, 10), { weekday: 'long', day: 'numeric', month: 'long' })}, ${local.slice(11, 16)}`;

export default function NextVisitCard({ saleId }: { saleId: string }) {
  const { can, hasModule } = useAuth();
  const allowed = can('agenda.create') && hasModule('agenda');
  const [data, setData] = useState<NextVisit | null>(null);
  const [version, setVersion] = useState(0);
  const [saving, setSaving] = useState('');
  const [booked, setBooked] = useState<Option | null>(null);
  const [error, setError] = useState('');
  const keys = useRef<Record<string, string>>({});

  useEffect(() => {
    if (!allowed) return;
    let active = true;
    api.get<NextVisit>(`/sales/${saleId}/next-visit`)
      .then((res) => { if (active) setData(res.data); })
      .catch(() => { if (active) setData(null); });
    return () => { active = false; };
  }, [allowed, saleId, version]);

  const book = async (option: Option) => {
    if (!data || saving) return;
    const slot = `${option.starts_at}|${option.professional_id}`;
    if (!keys.current[slot] && typeof crypto !== 'undefined' && 'randomUUID' in crypto) keys.current[slot] = crypto.randomUUID();
    try {
      setSaving(slot);
      setError('');
      await api.post('/appointments', {
        customer_id: data.customer_id,
        customer_dependent_id: data.customer_dependent_id ?? null,
        service_id: data.service_id,
        professional_id: option.professional_id,
        branch_id: option.branch_id,
        starts_at: option.starts_local,
        ...(keys.current[slot] ? { request_key: keys.current[slot] } : {}),
      });
      setBooked(option);
      window.dispatchEvent(new CustomEvent('appointments:changed', { detail: 'next-visit' }));
    } catch (err: any) {
      setError(err?.response?.status === 409 ? `${apiError(err, 'Esa hora se acaba de ocupar.')} Te mostramos otras horas.` : apiError(err, 'No se pudo agendar.'));
      if (err?.response?.status === 409) setVersion((current) => current + 1);
    } finally {
      setSaving('');
    }
  };

  if (!allowed || !data) return null;

  if (booked) {
    return (
      <p role="status" data-next-visit="booked" className="flex items-start gap-2 text-sm font-semibold text-emerald-800 bg-emerald-50 border border-emerald-200 rounded-xl px-4 py-3">
        <CalendarCheck size={17} className="mt-0.5 shrink-0" aria-hidden="true" />
        <span>Listo: {data.customer_name} vuelve el {when(booked.starts_local)}, con {booked.professional_name}.</span>
      </p>
    );
  }

  if (data.existing) {
    return (
      <p data-next-visit="existing" className="flex items-start gap-2 text-sm text-slate-700 bg-slate-50 border border-slate-200 rounded-xl px-4 py-3">
        <CalendarCheck size={17} className="mt-0.5 shrink-0" aria-hidden="true" />
        <span>Ya tiene su próxima cita: <strong>{when(data.existing.starts_local)}</strong>{data.existing.service ? `, ${data.existing.service}` : ''}{data.existing.professional ? ` con ${data.existing.professional}` : ''}.</span>
      </p>
    );
  }

  const options = data.options ?? [];
  if (options.length === 0) return error ? <ErrorAlert message={error} /> : null;

  return (
    <section data-next-visit="options" aria-labelledby={`next-visit-${saleId}`} className="rounded-xl border border-slate-200 p-4 space-y-3">
      <div>
        <h3 id={`next-visit-${saleId}`} className="flex items-center gap-2 text-base font-bold text-brand-ink"><CalendarPlus size={17} aria-hidden="true" /> ¿Agendamos la próxima?</h3>
        <p className="text-sm text-slate-600">{data.service_name} para {data.customer_name}. Toca una hora y queda agendada.</p>
      </div>
      <div className="space-y-2">
        {options.map((option) => {
          const slot = `${option.starts_at}|${option.professional_id}`;
          return (
            <button key={slot} type="button" data-next-option={option.starts_local} disabled={Boolean(saving)} onClick={() => book(option)} className="w-full min-h-[52px] flex items-center justify-between gap-3 px-3.5 py-2.5 rounded-lg border border-slate-200 text-left hover:border-brand-accent hover:bg-slate-50 transition-colors disabled:opacity-60">
              <span className="min-w-0">
                <span className="block text-sm font-bold text-slate-800 first-letter:uppercase">{when(option.starts_local)}</span>
                <span className="block text-xs text-slate-500">Con {option.professional_name}</span>
              </span>
              <span className="shrink-0 text-sm font-semibold text-slate-700">{saving === slot ? 'Agendando...' : <OfferPrice price={option.price} listPrice={option.list_price} percent={option.off_peak_percent} currency={data.currency} />}</span>
            </button>
          );
        })}
      </div>
      <ErrorAlert message={error} />
    </section>
  );
}
