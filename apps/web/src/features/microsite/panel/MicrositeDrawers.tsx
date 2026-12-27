'use client';

import { useState } from 'react';
import Link from 'next/link';
import { Plus, Trash2 } from 'lucide-react';
import { api } from '@/lib/axios';
import { ErrorAlert } from '@/app/components/common/Alert';
import DateField from '@/app/components/common/DateField';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import type { PublicInfo } from '@/features/booking/components/PublicBookingPage';
import type { MicrositeData, SiteConfig } from '../types';
import ImagePick, { IMAGE_HINT } from './ImagePick';

type Base = { data: MicrositeData; onClose: () => void; onSaved: (data: MicrositeData | null, message: string) => void };
type Draft = Base & { onDraft: (site: SiteConfig) => void };

function useSave(onSaved: Base['onSaved']) {
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const save = async (call: () => Promise<{ data: MicrositeData | { message?: string } }>, fresh = false) => {
    if (saving) return;
    setSaving(true);
    setError('');
    try {
      const res = await call();
      onSaved(fresh ? null : (res.data as MicrositeData), res.data.message ?? 'Cambios guardados.');
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar. Inténtalo otra vez.'));
    } finally {
      setSaving(false);
    }
  };
  return { saving, error, save };
}

const Count = ({ value, max }: { value: string; max: number }) => <span className="mt-1 block text-right text-xs text-slate-500">{value.length} de {max}</span>;

export function AboutForm({ data, onClose, onSaved, onDraft }: Draft) {
  const [about, setAbout] = useState(data.site.about ?? '');
  const { saving, error, save } = useSave(onSaved);
  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); save(() => api.put('/microsite', { about: about.trim() || null })); }} data-site-form="about">
      <label className="block">
        <span className={labelClass}>Cuenta quiénes son</span>
        <textarea rows={6} maxLength={600} value={about} onChange={(e) => { setAbout(e.target.value); onDraft({ ...data.site, about: e.target.value }); }} className={inputClass} placeholder="Desde cuándo atienden, qué hacen mejor y qué puede esperar quien los visita." />
        <Count value={about} max={600} />
      </label>
      <ErrorAlert message={error} />
      <DrawerFooter look="modern" onCancel={onClose} saving={saving} submitLabel="Guardar" />
    </form>
  );
}

export function OfferForm({ data, onClose, onSaved, onDraft }: Draft) {
  const [offer, setOffer] = useState(data.site.offer);
  const { saving, error, save } = useSave(onSaved);
  const change = (part: Partial<SiteConfig['offer']>) => {
    const next = { ...offer, ...part };
    setOffer(next);
    onDraft({ ...data.site, offer: next });
  };
  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); save(() => api.put('/microsite', { offer })); }} data-site-form="offer">
      <div className="flex items-center justify-between gap-3 rounded-xl border border-slate-200 px-4 py-3">
        <span className="text-sm font-semibold text-slate-800">Mostrarla en tu página</span>
        <Switch checked={offer.on} onChange={(on) => change({ on })} label="Mostrar la oferta en tu página" />
      </div>
      <label className="block"><span className={labelClass}>Título</span><input required={offer.on} maxLength={80} value={offer.title ?? ''} onChange={(e) => change({ title: e.target.value })} className={inputClass} placeholder="15 % menos los martes" /></label>
      <label className="block"><span className={labelClass}>Detalle (opcional)</span><input maxLength={160} value={offer.text ?? ''} onChange={(e) => change({ text: e.target.value })} className={inputClass} placeholder="Reservando en línea por la mañana" /></label>
      <div><span className={labelClass}>Hasta cuándo (opcional)</span><DateField ariaLabel="Hasta cuándo dura la oferta" value={offer.until ?? ''} onChange={(until) => change({ until: until || null })} placeholder="Sin fecha de fin" clearable /></div>
      <Select label="Servicio que se elige al tocar «Aprovechar» (opcional)" value={offer.service_id ?? ''} onChange={(e) => change({ service_id: String(e.target.value) || null })} options={data.services.map((s) => ({ value: s.id, label: s.name }))} placeholder="Que la persona elija" />
      <p className="text-xs text-slate-500">La oferta es un anuncio: no cambia tus precios. Si das un descuento, créalo también en Cupones o en Precio en horas vacías.</p>
      <ErrorAlert message={error} />
      <DrawerFooter look="modern" onCancel={onClose} saving={saving} submitLabel="Guardar" />
    </form>
  );
}

export function FaqForm({ data, onClose, onSaved, onDraft }: Draft) {
  const [rows, setRows] = useState(data.site.faq.length ? data.site.faq : [{ q: '', a: '' }]);
  const { saving, error, save } = useSave(onSaved);
  const change = (next: SiteConfig['faq']) => {
    setRows(next);
    onDraft({ ...data.site, faq: next.filter((row) => row.q.trim() && row.a.trim()) });
  };
  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); save(() => api.put('/microsite', { faq: rows.filter((row) => row.q.trim() || row.a.trim()) })); }} data-site-form="faq">
      <ul className="space-y-3">
        {rows.map((row, index) => (
          <li key={index} className="space-y-3 rounded-xl border border-slate-200 p-4">
            <div className="flex items-center justify-between"><b className="text-sm text-brand-ink">Pregunta {index + 1}</b><button type="button" aria-label={`Quitar la pregunta ${index + 1}`} onClick={() => change(rows.filter((_, i) => i !== index))} className="cursor-pointer rounded-lg p-1.5 text-slate-600 hover:bg-red-50 hover:text-red-600"><Trash2 size={15} /></button></div>
            <label className="block"><span className={labelClass}>Pregunta</span><input maxLength={120} value={row.q} onChange={(e) => change(rows.map((r, i) => (i === index ? { ...r, q: e.target.value } : r)))} className={inputClass} placeholder="¿Puedo cambiar mi cita?" /></label>
            <label className="block"><span className={labelClass}>Respuesta</span><textarea rows={3} maxLength={500} value={row.a} onChange={(e) => change(rows.map((r, i) => (i === index ? { ...r, a: e.target.value } : r)))} className={inputClass} /></label>
          </li>
        ))}
      </ul>
      {rows.length < 10 && <button type="button" onClick={() => change([...rows, { q: '', a: '' }])} className="inline-flex cursor-pointer items-center gap-1.5 text-sm font-bold text-brand-accent hover:text-brand-ink"><Plus size={15} /> Agregar otra pregunta</button>}
      <ErrorAlert message={error} />
      <DrawerFooter look="modern" onCancel={onClose} saving={saving} submitLabel="Guardar" />
    </form>
  );
}

export function CoverForm({ data, onClose, onSaved }: Base) {
  const info = data.info as unknown as PublicInfo;
  const page = info.page;
  const [title, setTitle] = useState(page.title === info.name ? '' : page.title);
  const [text, setText] = useState(page.description ?? '');
  const { saving, error, save } = useSave(onSaved);
  const upload = (file: File) => {
    const body = new FormData();
    body.append('cover', file);
    save(() => api.post('/booking-page/cover', body, { headers: { 'Content-Type': 'multipart/form-data' } }).then(() => ({ data: { message: 'Portada guardada.' } })), true);
  };
  return (
    <form className="space-y-5" onSubmit={(e) => { e.preventDefault(); save(() => api.put('/booking-page', { title: title.trim() || null, description: text.trim() || null }).then(() => ({ data: { message: 'Portada guardada.' } })), true); }} data-site-form="cover">
      <div className="space-y-2">
        <span className={labelClass}>Foto de portada</span>
        {page.cover_url ? <img src={page.cover_url} alt="Tu portada actual" className="aspect-[16/9] w-full rounded-xl object-cover" /> : <p className="rounded-xl border border-dashed border-slate-300 px-4 py-6 text-center text-sm text-slate-600">Sin foto: se ve el color de tu marca.</p>}
        <ImagePick name="cover" label={page.cover_url ? 'Cambiar foto' : 'Subir foto'} busy={saving} onPick={upload} onReset={page.cover_url ? () => save(() => api.delete('/booking-page/cover').then(() => ({ data: { message: 'Volviste a la portada original.' } })), true) : undefined} />
        <p className="text-xs text-slate-500">{IMAGE_HINT} Mejor horizontal.</p>
      </div>
      <label className="block"><span className={labelClass}>Nombre que se ve</span><input maxLength={120} value={title} onChange={(e) => setTitle(e.target.value)} className={inputClass} placeholder={info.name} /></label>
      <label className="block"><span className={labelClass}>Frase de bienvenida</span><textarea rows={3} maxLength={600} value={text} onChange={(e) => setText(e.target.value)} className={inputClass} placeholder="Reserva en línea a la hora que quieras." /></label>
      <ErrorAlert message={error} />
      <DrawerFooter look="modern" onCancel={onClose} saving={saving} submitLabel="Guardar" />
    </form>
  );
}

export function PhotoForm({ data, id, onClose, onSaved }: Base & { id: string }) {
  const photo = data.preview.photos.find((row) => row.id === id);
  const [caption, setCaption] = useState(photo?.caption ?? '');
  const { saving, error, save } = useSave(onSaved);
  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); save(() => api.put(`/microsite/photos/${id}`, { caption: caption.trim() || null }), true); }} data-site-form="photo">
      {photo && <img src={photo.small} alt="" className="aspect-[4/3] w-full rounded-xl object-cover" />}
      <label className="block"><span className={labelClass}>Descripción</span><input maxLength={80} value={caption} onChange={(e) => setCaption(e.target.value)} className={inputClass} placeholder="Así atendemos" /><Count value={caption} max={80} /></label>
      <p className="text-xs text-slate-500">También la leen en voz alta los lectores de pantalla. Para cambiar la foto o su orden, entra a <Link href="/marketplace#marketplace-photos" className="font-bold text-brand-accent hover:text-brand-ink">Fotos de tu ficha</Link>.</p>
      <ErrorAlert message={error} />
      <DrawerFooter look="modern" onCancel={onClose} saving={saving} submitLabel="Guardar" />
    </form>
  );
}
