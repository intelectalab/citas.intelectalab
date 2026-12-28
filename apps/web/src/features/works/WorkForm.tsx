'use client';

import { useEffect, useRef, useState } from 'react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import { ErrorAlert } from '@/app/components/common/Alert';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import CustomerPicker, { type PickedCustomer } from '@/features/customers/components/CustomerPicker';
import ImagePick, { IMAGE_HINT } from '@/features/microsite/panel/ImagePick';
import type { WorkPhoto, WorkPhotosPage } from '@/features/microsite/types';

type Side = 'before' | 'after';

export default function WorkForm({ page, photo, onClose, onSaved }: { page: WorkPhotosPage; photo: WorkPhoto | null; onClose: () => void; onSaved: (message: string) => void }) {
  const vocab = useVocabulary();
  const { can } = useAuth();
  const [files, setFiles] = useState<Partial<Record<Side, { file: File; url: string }>>>({});
  const [professional, setProfessional] = useState(photo?.professional.id ?? page.own_professional_id ?? (page.professionals.length === 1 ? page.professionals[0].id : ''));
  const [service, setService] = useState(photo?.service?.id ?? '');
  const [customer, setCustomer] = useState<PickedCustomer | null>(null);
  const [known, setKnown] = useState(photo?.customer ?? null);
  const [caption, setCaption] = useState(photo?.caption ?? '');
  const [consent, setConsent] = useState(photo?.consent ?? false);
  const [published, setPublished] = useState(photo?.published ?? false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  const urls = useRef<string[]>([]);

  useEffect(() => () => { urls.current.forEach((url) => URL.revokeObjectURL(url)); }, []);

  const pick = (side: Side, file: File) => {
    const url = URL.createObjectURL(file);
    urls.current.push(url);
    setFiles((current) => ({ ...current, [side]: { file, url } }));
  };

  const customerId = customer?.id ?? known?.id ?? null;
  const needsPerson = page.sensitive && !customerId;
  const locked = !page.can_publish && !photo?.published;

  const pickPerson = (next: { id: string } | null) => {
    if (photo?.consent && next?.id !== photo.customer?.id) { setConsent(false); setPublished(false); }
  };

  const submit = async (event: React.FormEvent) => {
    event.preventDefault();
    if (saving) return;
    if (!photo && !files.after) { setError('Sube la foto del resultado.'); return; }
    if (!professional) { setError('Elige quién hizo el trabajo.'); return; }
    const values = { professional_id: professional, service_id: service || null, customer_id: customerId, caption: caption.trim() || null, consent, published: consent && published };
    setSaving(true);
    setError('');
    try {
      let message: string;
      if (photo) {
        message = (await api.put<WorkPhoto>(`/work-photos/${photo.id}`, values)).data.message ?? '';
      } else {
        const body = new FormData();
        Object.entries(values).forEach(([key, value]) => { if (value !== null) body.append(key, typeof value === 'boolean' ? (value ? '1' : '0') : value); });
        body.append('after', files.after!.file);
        if (files.before) body.append('before', files.before.file);
        message = (await api.post<WorkPhoto>('/work-photos', body, { headers: { 'Content-Type': 'multipart/form-data' } })).data.message ?? '';
      }
      onSaved(message);
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar la foto.'));
    } finally {
      setSaving(false);
    }
  };

  const slot = (side: Side, title: string) => {
    const src = files[side]?.url ?? photo?.[side] ?? null;
    return (
      <div className="space-y-2" data-work-side={side}>
        <span className={labelClass}>{title}</span>
        <div className="grid aspect-square place-items-center overflow-hidden rounded-xl border border-dashed border-slate-300 bg-slate-50">
          {src ? <img src={src} alt={title} className="h-full w-full object-cover" /> : <span className="px-3 text-center text-xs text-slate-500">Sin foto</span>}
        </div>
        {!photo && <ImagePick name={side} label={src ? 'Cambiar' : 'Subir'} onPick={(file) => pick(side, file)} onReset={src ? () => setFiles((current) => ({ ...current, [side]: undefined })) : undefined} resetLabel="Quitar" />}
      </div>
    );
  };

  return (
    <form onSubmit={submit} className="space-y-5" data-work-form>
      <div className="grid grid-cols-2 gap-3">{slot('before', 'Antes (opcional)')}{slot('after', 'Después')}</div>
      {!photo && <p className="text-xs text-slate-500">{IMAGE_HINT} Se le quita la ubicación y los demás datos escondidos.</p>}

      <Select label={`${vocab.pro} que hizo el trabajo`} required clearable={false} disabled={page.own_professional_id !== null} value={professional} onChange={(e) => setProfessional(String(e.target.value))} options={page.professionals.map((p) => ({ value: p.id, label: p.name }))} />
      <Select label="Servicio (opcional)" value={service} onChange={(e) => setService(String(e.target.value))} options={page.services.map((s) => ({ value: s.id, label: s.name }))} />

      <div>
        {((known && !customer) || !can('customers.view')) && <span className={labelClass}>{vocab.client}{page.sensitive ? '' : ' (opcional)'}</span>}
        {known && !customer ? (
          <p className="flex items-center justify-between gap-3 rounded-lg border border-slate-200 px-3.5 py-2.5 text-sm text-slate-800">{known.name}<button type="button" onClick={() => { setKnown(null); pickPerson(null); }} className="cursor-pointer font-bold text-brand-accent hover:text-brand-ink">Quitar</button></p>
        ) : can('customers.view') ? <CustomerPicker value={customer} required={page.sensitive && published} onChange={(next) => { setCustomer(next); pickPerson(next); }} /> : <p className="text-sm text-slate-500">Pide a tu equipo que indique de quién es la foto.</p>}
        <p className="mt-1 text-xs text-slate-500">No se muestra en tu página. Si borras sus datos, sus fotos se borran también.</p>
      </div>

      <label className="block"><span className={labelClass}>Texto (opcional)</span><input maxLength={160} value={caption} onChange={(e) => setCaption(e.target.value)} className={inputClass} placeholder="Balayage en tonos miel" /></label>

      <div className="space-y-3 rounded-xl border border-slate-200 p-4">
        <div className="flex items-start justify-between gap-3">
          <span><b className="block text-sm text-slate-800">La persona dio su permiso</b><span className="text-xs text-slate-500">{page.sensitive ? 'Que acepte por escrito que su foto, que puede mostrar algo de su salud, se vea en internet. Guarda ese permiso en su ficha.' : 'Que acepte que su foto se vea en internet. Queda anotado quién lo registró y cuándo.'}</span></span>
          <Switch checked={consent} onChange={(value) => { setConsent(value); if (!value) setPublished(false); }} label="La persona dio su permiso" />
        </div>
        <div className="flex items-start justify-between gap-3">
          <span><b className="block text-sm text-slate-800">Mostrar en tu página</b><span className="text-xs text-slate-500">{locked ? 'En tu negocio las publica otra persona del equipo.' : !consent ? 'Sin permiso no se puede publicar.' : needsPerson ? 'Elige de quién es la foto para publicarla.' : `Se ven las ${page.public_limit} más recientes.`}</span></span>
          <Switch checked={published} disabled={!consent || needsPerson || locked} onChange={setPublished} label="Mostrar en tu página" />
        </div>
      </div>

      <ErrorAlert message={error} />
      <DrawerFooter look="modern" onCancel={onClose} saving={saving} submitLabel="Guardar" />
    </form>
  );
}
