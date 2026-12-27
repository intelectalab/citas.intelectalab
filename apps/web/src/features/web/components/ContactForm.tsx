'use client';

import { useState } from 'react';
import Link from 'next/link';
import { Loader2 } from 'lucide-react';
import { api } from '@/lib/axios';
import type { WebMessage } from '../web';

export default function ContactForm({ businessType }: { businessType?: string }) {
  const [form, setForm] = useState({ name: '', phone: '', business: '', consent: false, website: '' });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [done, setDone] = useState('');

  const send = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError('');
    try {
      let utm: Record<string, string> = {};
      try { utm = JSON.parse(localStorage.getItem('site_utm') ?? '{}') ?? {}; } catch {}
      const res = await api.post<WebMessage>('/web/leads', { ...form, business_type: businessType || null, utm });
      setDone(res.data.message ?? '¡Gracias! Te llamaremos pronto.');
    } catch (err: any) {
      setError(err.response?.data?.message ?? 'No pudimos enviar tus datos. Inténtalo otra vez.');
    } finally {
      setBusy(false);
    }
  };

  const field = 'mt-1.5 block w-full min-h-12 px-3.5 bg-white border border-slate-500 rounded-lg text-base text-ink';
  const label = 'block text-[15px] font-semibold text-brand-ink';

  if (done) {
    return <p role="status" className="self-start p-6 rounded-3xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-lg font-semibold" data-contact-done>{done}</p>;
  }

  return (
    <form onSubmit={send} className="w-full bg-white border border-slate-200 rounded-3xl p-6 sm:p-8 space-y-4" data-contact-form>
      <div className="space-y-1"><h3 className="text-2xl font-semibold text-brand-ink">Te llamamos</h3><p className="text-ink-soft">Déjanos tu nombre y celular.</p></div>
      <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <label className={label}>Tu nombre<input required minLength={2} maxLength={150} autoComplete="name" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} className={field} /></label>
        <label className={label}>Tu celular<input required minLength={6} maxLength={30} inputMode="tel" autoComplete="tel" value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} className={field} /></label>
      </div>
      <label className={label}>Nombre de tu negocio (opcional)<input maxLength={200} autoComplete="organization" value={form.business} onChange={(e) => setForm({ ...form, business: e.target.value })} className={field} /></label>
      <input tabIndex={-1} autoComplete="off" aria-hidden="true" value={form.website} onChange={(e) => setForm({ ...form, website: e.target.value })} className="hidden" name="website" />
      <label className="flex items-start gap-3 min-h-11 text-ink-soft cursor-pointer">
        <input type="checkbox" checked={form.consent} onChange={(e) => setForm({ ...form, consent: e.target.checked })} className="mt-0.5 w-5 h-5 shrink-0 accent-[var(--brand-solid)]" required />
        <span>Acepto que me contacten y la <Link href="/legal/privacidad" className="font-semibold text-brand-ink underline underline-offset-2">política de privacidad</Link>.</span>
      </label>
      {error && <p role="alert" className="font-semibold text-rose-700">{error}</p>}
      <button type="submit" disabled={busy} className="w-full min-h-12 inline-flex items-center justify-center gap-2 px-5 font-semibold bg-brand text-white rounded-lg hover:bg-brand-hover disabled:opacity-60 cursor-pointer">
        {busy && <Loader2 size={15} className="animate-spin" />} Quiero que me llamen
      </button>
    </form>
  );
}
