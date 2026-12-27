'use client';

import { useState } from 'react';
import { Loader2 } from 'lucide-react';
import type { SitioSchemas } from '@/types/panel';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert } from '@/app/components/common/Alert';
import { labelClass } from '@/app/components/ui/forms/styles';
import { TextInput, primaryButton } from './siteForm';

export type HomeValues = SitioSchemas['SiteHomeValues'];

export default function HomeDrawer({ part, data, onSave, onClose }: { part: string; data: SitioSchemas['SiteHomeData']; onSave: (values: HomeValues) => Promise<string | null>; onClose: () => void }) {
  const [form, setForm] = useState<HomeValues>(data.values);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const set = (values: Partial<HomeValues>) => setForm({ ...form, ...values });
  const land = (values: Partial<HomeValues['landing']>) => set({ landing: { ...form.landing, ...values } });
  const text = form.home_texts[part];
  const label = part === 'landing' ? 'Portada' : part === 'promo' ? 'Barra de promoción' : data.sections.find((section) => section.id === part)?.label ?? '';

  const submit = async (event: React.FormEvent) => {
    event.preventDefault();
    setBusy(true);
    const message = await onSave(form);
    setBusy(false);
    if (message) setError(message);
    else onClose();
  };

  return (
    <FormDrawer isOpen onClose={onClose} title={label} subtitle="Se guarda como borrador hasta que publiques">
      <form onSubmit={submit} className="space-y-4" data-home-form={part}>
        {part === 'landing' && (
          <>
            <TextInput label="Título" value={form.landing.title} onChange={(title) => land({ title })} max={120} />
            <TextInput label="Continuación del título (opcional)" value={form.landing.highlight} onChange={(highlight) => land({ highlight })} max={80} />
            <TextInput label="Texto" value={form.landing.description} onChange={(description) => land({ description })} max={300} area />
            <TextInput label="Botón principal" value={form.landing.primary_button} onChange={(primary_button) => land({ primary_button })} max={30} />
            <TextInput label="Segundo botón" value={form.landing.secondary_button} onChange={(secondary_button) => land({ secondary_button })} max={30} />
          </>
        )}
        {part === 'promo' && (
          <>
            <div className="flex items-center justify-between gap-3 rounded-xl border border-slate-200 px-4 py-3"><span className="text-sm font-semibold text-slate-700">Mostrar la barra</span><Switch label="Mostrar la barra de promoción" checked={form.promo_enabled} onChange={(promo_enabled) => set({ promo_enabled })} /></div>
            <TextInput label="Texto" value={form.promo_text} onChange={(promo_text) => set({ promo_text })} max={160} />
            <TextInput label="Cupón (opcional)" value={form.promo_coupon} onChange={(promo_coupon) => set({ promo_coupon: promo_coupon.toUpperCase() })} max={30} hint="Letras, números y guiones" />
          </>
        )}
        {part === 'rubros' && (
          <>
            <TextInput label="Título" value={form.rubros_title} onChange={(rubros_title) => set({ rubros_title })} max={120} />
            <TextInput label="Texto" value={form.rubros_text} onChange={(rubros_text) => set({ rubros_text })} max={300} area />
            <div className="space-y-2">
              <span className={labelClass}>Rubros con foto grande</span>
              {[0, 1].map((index) => <Select key={index} ariaLabel={`Foto grande ${index + 1}`} value={form.big_rubros[index] ?? ''} options={data.rubros.filter((rubro) => rubro.value === form.big_rubros[index] || !form.big_rubros.includes(rubro.value))} placeholder="Elige un rubro" onChange={(e) => { const next = [...form.big_rubros]; next[index] = String(e.target.value ?? ''); set({ big_rubros: next.filter(Boolean) }); }} />)}
              <p className="text-xs text-slate-500">Las fotos se cambian en la pestaña Fotos.</p>
            </div>
          </>
        )}
        {part === 'planes' && (
          <>
            <TextInput label="Título" value={form.pricing_title} onChange={(pricing_title) => set({ pricing_title })} max={120} />
            <TextInput label="Texto" value={form.pricing_text} onChange={(pricing_text) => set({ pricing_text })} max={300} area />
          </>
        )}
        {text && (
          <>
            <TextInput label="Título" value={text.title} onChange={(title) => set({ home_texts: { ...form.home_texts, [part]: { ...text, title } } })} max={120} />
            <TextInput label="Texto (opcional)" value={text.text ?? null} onChange={(value) => set({ home_texts: { ...form.home_texts, [part]: { ...text, text: value || null } } })} max={300} area />
          </>
        )}
        <ErrorAlert message={error} />
        <button type="submit" disabled={busy} className={`${primaryButton} w-full`}>{busy && <Loader2 size={16} className="animate-spin" />} Guardar borrador</button>
      </form>
    </FormDrawer>
  );
}
