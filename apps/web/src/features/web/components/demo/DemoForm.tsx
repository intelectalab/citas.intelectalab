'use client';

import { useState } from 'react';
import Link from 'next/link';
import { Loader2 } from 'lucide-react';
import type { SitioSchemas } from '@/types/panel';
import { api } from '@/lib/axios';
import Select from '@/app/components/common/Select';

type Day = SitioSchemas['DemoDay'];

export function dayLabel(date: string): string {
  const parts = new Intl.DateTimeFormat('es-PE', { weekday: 'short', day: 'numeric', timeZone: 'UTC' }).formatToParts(new Date(`${date}T12:00:00Z`));
  const weekday = (parts.find((part) => part.type === 'weekday')?.value ?? '').replace('.', '').slice(0, 3);
  return `${weekday.charAt(0).toUpperCase()}${weekday.slice(1)} ${parts.find((part) => part.type === 'day')?.value ?? ''}`;
}

const longDay = (date: string) => new Date(`${date}T12:00:00Z`).toLocaleDateString('es-PE', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' });

export default function DemoForm({ days, types }: { days: Day[]; types: { value: string; label: string }[] }) {
  const [form, setForm] = useState({ name: '', phone: '', business: '', business_type: '', consent: false, website: '' });
  const [date, setDate] = useState(days[0]?.date ?? '');
  const [slot, setSlot] = useState(days[0]?.slots[0]?.value ?? '');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [done, setDone] = useState<{ message: string; when: string } | null>(null);
  const day = days.find((item) => item.date === date);

  const pickDay = (next: Day) => {
    setDate(next.date);
    if (!next.slots.some((item) => item.value === slot)) setSlot(next.slots[0]?.value ?? '');
  };

  const send = async (event: React.FormEvent) => {
    event.preventDefault();
    setBusy(true);
    setError('');
    try {
      let utm: Record<string, string> = {};
      try { utm = JSON.parse(localStorage.getItem('site_utm') ?? '{}') ?? {}; } catch {}
      const res = await api.post<{ message?: string }>('/web/leads', { ...form, business_type: form.business_type || null, form: 'demo', preferred_on: date, preferred_slot: slot, utm });
      setDone({ message: res.data.message ?? '¡Gracias! Te escribiremos para confirmar el día y la hora.', when: `${longDay(date)}, ${day?.slots.find((item) => item.value === slot)?.spoken ?? ''}` });
    } catch (err) {
      const data = (err as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }).response?.data;
      setError(Object.values(data?.errors ?? {})[0]?.[0] ?? data?.message ?? 'No pudimos enviar tu pedido. Tus datos siguen aquí: inténtalo otra vez.');
    } finally {
      setBusy(false);
    }
  };

  const box = 'rounded-3xl bg-white p-5 sm:p-8 text-ink';

  if (done) {
    const rubro = types.find((type) => type.value === form.business_type);
    return (
      <div className={`${box} space-y-4`} role="status" data-demo-done>
        <h2 className="text-2xl sm:text-3xl font-semibold text-brand-ink">Recibimos tu pedido, {form.name.trim().split(' ')[0]}</h2>
        <p className="text-lg">{done.message}</p>
        <dl className="divide-y divide-slate-200 border-y border-slate-200">
          <div className="flex justify-between gap-4 py-3"><dt className="text-ink-soft">Prefieres</dt><dd className="text-right font-semibold">{done.when}</dd></div>
          {form.business && <div className="flex justify-between gap-4 py-3"><dt className="text-ink-soft">Negocio</dt><dd className="text-right font-semibold">{form.business}</dd></div>}
          <div className="flex justify-between gap-4 py-3"><dt className="text-ink-soft">Celular</dt><dd className="font-semibold">{form.phone}</dd></div>
        </dl>
        <p className="text-ink-soft">Todavía no es una cita confirmada: una persona del equipo te escribirá para acordar la hora.</p>
        <Link href={rubro ? `/rubros/${rubro.value}` : '/rubros'} className="inline-block font-semibold text-brand-ink underline underline-offset-4">Mientras tanto, mira {rubro ? `qué trae para ${rubro.label.toLowerCase()}` : 'qué trae cada rubro'}</Link>
      </div>
    );
  }

  const field = 'mt-1.5 block w-full min-h-12 rounded-lg border border-slate-500 bg-white px-3.5 text-base text-ink';
  const label = 'block text-[15px] font-semibold text-brand-ink';
  const choice = (on: boolean) => `min-h-12 rounded-lg border px-2 text-[15px] font-semibold cursor-pointer ${on ? 'border-brand bg-brand text-white' : 'border-slate-500 bg-white text-brand-ink hover:bg-slate-50'}`;

  return (
    <form onSubmit={send} className={`${box} space-y-4`} data-demo-form>
      <h2 className="text-2xl sm:text-[1.7rem] font-semibold text-brand-ink">Elige cuándo te conviene</h2>
      <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <label className={label}>Tu nombre<input required minLength={2} maxLength={150} autoComplete="name" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} className={field} /></label>
        <label className={label}>Tu celular<input required minLength={6} maxLength={30} inputMode="tel" autoComplete="tel" value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} className={field} /></label>
        <label className={label}>Nombre de tu negocio<input maxLength={200} autoComplete="organization" value={form.business} onChange={(e) => setForm({ ...form, business: e.target.value })} className={field} /></label>
        <div className="[&_[role=combobox]]:min-h-12 [&_[role=combobox]]:rounded-lg [&_[role=combobox]]:border-slate-500 [&_[role=combobox]]:text-base"><span className={`${label} mb-1.5`}>Rubro</span><Select ariaLabel="Rubro" value={form.business_type} onChange={(e) => setForm({ ...form, business_type: String(e.target.value ?? '') })} options={types} placeholder="Elige tu rubro" /></div>
      </div>
      <div role="group" aria-labelledby="demo-dia"><span id="demo-dia" className={label}>Día</span><div className="mt-1.5 grid grid-cols-2 sm:grid-cols-4 gap-2">{days.map((item) => <button key={item.date} type="button" aria-pressed={item.date === date} aria-label={longDay(item.date)} onClick={() => pickDay(item)} className={choice(item.date === date)}>{dayLabel(item.date)}</button>)}</div></div>
      <div role="group" aria-labelledby="demo-horario"><span id="demo-horario" className={label}>Horario</span><div className="mt-1.5 grid grid-cols-3 gap-2">{(day?.slots ?? []).map((item) => <button key={item.value} type="button" aria-pressed={item.value === slot} aria-label={`${item.label}, ${item.spoken}`} onClick={() => setSlot(item.value)} className={choice(item.value === slot)}>{item.label}</button>)}</div></div>
      <input tabIndex={-1} autoComplete="off" aria-hidden="true" value={form.website} onChange={(e) => setForm({ ...form, website: e.target.value })} className="hidden" name="website" />
      <label className="flex min-h-11 items-center gap-3 cursor-pointer"><input type="checkbox" required checked={form.consent} onChange={(e) => setForm({ ...form, consent: e.target.checked })} className="h-5 w-5 shrink-0 accent-[var(--brand-solid)]" /><span>Acepto que me contacten y la <Link href="/legal/privacidad" className="underline underline-offset-2">política de privacidad</Link>.</span></label>
      {error && <p role="alert" className="font-semibold text-rose-700">{error}</p>}
      <button type="submit" disabled={busy} className="inline-flex w-full min-h-12 items-center justify-center gap-2 rounded-lg bg-cta px-5 font-semibold text-cta-on hover:bg-cta-hover disabled:opacity-60 cursor-pointer">{busy && <Loader2 size={18} className="animate-spin" />} Pedir mi demostración</button>
      <p className="text-ink-soft">Gratis y sin compromiso. Eliges una preferencia; te confirmamos la hora por WhatsApp o llamada.</p>
    </form>
  );
}
