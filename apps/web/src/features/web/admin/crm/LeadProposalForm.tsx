'use client';

import { useEffect, useRef, useState } from 'react';
import { Copy } from 'lucide-react';
import { api } from '@/lib/axios';
import type { SitioSchemas } from '@/types/panel';
import Select from '@/app/components/common/Select';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import { limaDay, money, type Lead, type LeadOptions } from '../leads';
import { Labeled, SaveButton, ghost } from './ui';

type Quote = SitioSchemas['LeadProposalQuote'];
type Created = SitioSchemas['LeadProposalCreated'];

const CHANNELS = [{ value: 'link', label: 'Copiar el enlace' }, { value: 'whatsapp', label: 'WhatsApp' }, { value: 'email', label: 'Correo' }];

export default function LeadProposalForm({ lead, plans, onCreated }: { lead: Lead; plans: LeadOptions['plans']; onCreated: () => void }) {
  const [form, setForm] = useState({ plan_id: plans.some((plan) => plan.value === lead.plan_id) ? lead.plan_id ?? '' : '', cycle: 'monthly', coupon_code: lead.coupon ?? '', channel: 'link' });
  const [quote, setQuote] = useState<{ key: string; data?: Quote; error?: string } | null>(null);
  const [created, setCreated] = useState<Created | null>(null);
  const [error, setError] = useState('');
  const [copied, setCopied] = useState(false);
  const [busy, setBusy] = useState(false);
  const linkRef = useRef<HTMLInputElement>(null);
  const key = JSON.stringify([form.plan_id, form.cycle, form.coupon_code.trim()]);

  useEffect(() => {
    if (created) return;
    let live = true;
    const [plan_id, cycle, coupon_code] = JSON.parse(key) as string[];
    if (!plan_id) return;
    const timer = window.setTimeout(() => {
      api.post<Quote>(`/admin/web/leads/${lead.id}/proposals`, { plan_id, cycle, coupon_code: coupon_code || null, preview: true })
        .then((res) => { if (live) setQuote({ key, data: res.data }); })
        .catch((err) => { if (live) setQuote({ key, error: apiError(err, 'No se pudo calcular el importe.') }); });
    }, 350);
    return () => { live = false; window.clearTimeout(timer); };
  }, [key, lead.id, created]);

  const current = quote?.key === key ? quote : null;

  const save = async (event: React.FormEvent) => {
    event.preventDefault();
    try {
      setBusy(true);
      setError('');
      const res = await api.post<Created>(`/admin/web/leads/${lead.id}/proposals`, { ...form, coupon_code: form.coupon_code.trim() || null });
      setCreated(res.data);
      onCreated();
    } catch (err) {
      setError(apiError(err, 'No se pudo crear la propuesta.'));
    } finally { setBusy(false); }
  };

  const copy = async () => {
    if (!created) return;
    try {
      await navigator.clipboard.writeText(created.url);
      setCopied(true);
    } catch {
      linkRef.current?.select();
    }
  };

  if (created) {
    return (
      <div className="space-y-4" data-proposal-done>
        {created.sent ? <SuccessAlert message={created.message} /> : <ErrorAlert message={created.message} />}
        <p className="text-sm text-slate-600">Plan {created.plan_name}. Primer pago: <strong className="text-brand-ink">{money(created.currency_symbol, created.amount)}</strong>. Vale hasta el {limaDay(created.expires_at).split('-').reverse().join('/')}.</p>
        <Labeled label="Enlace de la propuesta" htmlFor="proposal-url"><input id="proposal-url" ref={linkRef} readOnly value={created.url} onFocus={(e) => e.target.select()} className={inputClass} /></Labeled>
        <button type="button" data-copy-proposal onClick={copy} className={ghost}><Copy size={14} /> {copied ? 'Copiado' : 'Copiar enlace'}</button>
        <p className="text-xs text-slate-500">Guárdalo ahora: por seguridad no se vuelve a mostrar. Si lo pierdes, crea otra propuesta.</p>
      </div>
    );
  }

  return (
    <form className="space-y-4" data-proposal-form onSubmit={save}>
      <Labeled label="Plan"><Select ariaLabel="Plan de la propuesta" clearable={false} value={form.plan_id} onChange={(e) => setForm({ ...form, plan_id: String(e.target.value) })} options={plans} placeholder="Elige el plan" /></Labeled>
      <div className="grid grid-cols-1 min-[420px]:grid-cols-2 gap-3">
        <Labeled label="Cómo pagaría"><Select ariaLabel="Cómo pagaría" clearable={false} value={form.cycle} onChange={(e) => setForm({ ...form, cycle: String(e.target.value) })} options={[{ value: 'monthly', label: 'Mes a mes' }, { value: 'yearly', label: 'Un año completo' }]} /></Labeled>
        <Labeled label="Cupón (opcional)" htmlFor="proposal-coupon"><input id="proposal-coupon" maxLength={30} value={form.coupon_code} onChange={(e) => setForm({ ...form, coupon_code: e.target.value.toUpperCase() })} className={inputClass} /></Labeled>
      </div>
      <div className="rounded-xl bg-slate-50 border border-slate-200 p-4 text-sm" aria-live="polite" data-proposal-quote>
        {!form.plan_id ? <p className="text-slate-500">Elige un plan para ver el importe.</p> : !current ? <p className="text-slate-500">Calculando…</p> : current.error ? <p className="font-semibold text-rose-700">{current.error}</p> : current.data && (
          <dl className="space-y-1.5">
            <div className="flex justify-between gap-3"><dt className="text-slate-600">Precio {form.cycle === 'yearly' ? 'por un año' : 'por un mes'}</dt><dd className="font-semibold">{money(current.data.currency_symbol, current.data.price)}</dd></div>
            {Number(current.data.discount) > 0 && <div className="flex justify-between gap-3"><dt className="text-slate-600">Descuento{current.data.coupon_text ? ` (${current.data.coupon_text})` : ''}</dt><dd className="font-semibold text-emerald-700">- {money(current.data.currency_symbol, current.data.discount)}</dd></div>}
            <div className="flex justify-between gap-3 pt-1.5 border-t border-slate-200"><dt className="font-bold text-brand-ink">Primer pago</dt><dd className="text-lg font-black text-brand-ink">{money(current.data.currency_symbol, current.data.amount)}</dd></div>
          </dl>
        )}
      </div>
      <Labeled label="Cómo la envías"><Select ariaLabel="Cómo la envías" clearable={false} value={form.channel} onChange={(e) => setForm({ ...form, channel: String(e.target.value) })} options={CHANNELS.filter((c) => c.value === 'link' || (c.value === 'email' ? lead.email : lead.phone))} /></Labeled>
      <ErrorAlert message={error} />
      <SaveButton busy={busy} name="proposal" disabled={!current?.data}>{form.channel === 'link' ? 'Crear propuesta' : 'Enviar propuesta'}</SaveButton>
    </form>
  );
}
