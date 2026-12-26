'use client';

import { useEffect, useRef, useState } from 'react';
import { Crop, ImagePlus, Images, Loader2, RotateCcw } from 'lucide-react';
import Badge from '@/app/components/common/Badge';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import SectionTitle from '@/app/components/common/SectionTitle';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import SiteImage from '@/features/web/components/SiteImage';
import { api } from '@/lib/axios';
import type { SitioSchemas } from '@/types/panel';
import SiteTabs from './SiteTabs';

type Data = SitioSchemas['SiteImagesData'];
type Item = SitioSchemas['SiteImage'];

const TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const MAX = 10 * 1024 * 1024;
const button = 'inline-flex items-center gap-1.5 min-h-11 sm:min-h-0 px-3 py-2 text-xs font-semibold border rounded-lg cursor-pointer disabled:opacity-50';
const limit = (value: number) => Math.min(100, Math.max(0, Math.round(value)));

export default function SiteImagesPage() {
  const [data, setData] = useState<Data | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [warning, setWarning] = useState('');
  const [busy, setBusy] = useState<string | null>(null);
  const [restoring, setRestoring] = useState<Item | null>(null);
  const [framing, setFraming] = useState<Item | null>(null);
  const [target, setTarget] = useState<Item | null>(null);
  const input = useRef<HTMLInputElement>(null);

  const load = () => api.get<Data>('/admin/site/images').then((res) => setData(res.data));

  useEffect(() => {
    load().catch((err) => setError(apiError(err, 'No se pudieron cargar las fotos del sitio.')));
  }, []);

  const replace = (item: Item) => setData((current) => (current ? { ...current, items: current.items.map((row) => (row.slot === item.slot ? { ...row, ...item } : row)) } : current));

  const clean = () => {
    setError('');
    setNotice('');
    setWarning('');
  };

  const upload = async (item: Item, file: File | undefined) => {
    if (!file) return;
    clean();
    if (!TYPES.includes(file.type)) {
      setError('La foto debe ser JPG, PNG o WEBP.');
      return;
    }
    if (file.size > MAX) {
      setError('La foto pesa más de 10 MB. Usa una más liviana.');
      return;
    }
    try {
      setBusy(item.slot);
      const form = new FormData();
      form.append('file', file);
      const res = await api.post<SitioSchemas['SiteImageSaved']>(`/admin/site/images/${item.slot}`, form, { headers: { 'Content-Type': 'multipart/form-data' } });
      const { notice: small, ...saved } = res.data;
      replace(saved);
      setNotice(`Listo: cambiaste la foto de «${item.label}». En el sitio puede tardar hasta un minuto en verse.`);
      setWarning(small ?? '');
    } catch (err) {
      setError(apiError(err, 'No se pudo subir la foto.'));
    } finally {
      setBusy(null);
    }
  };

  const restore = async () => {
    if (!restoring) return;
    clean();
    try {
      setBusy(restoring.slot);
      await api.delete(`/admin/site/images/${restoring.slot}`);
      await load();
      setNotice(`«${restoring.label}» volvió a su foto original.`);
    } catch (err) {
      setError(apiError(err, 'No se pudo volver a la original.'));
    } finally {
      setBusy(null);
      setRestoring(null);
    }
  };

  return (
    <div className="space-y-5 pb-10 font-sans text-ink" data-site-images>
      <div>
        <h1 className="flex items-center gap-2.5 text-2xl font-semibold text-brand-ink tracking-tight"><Images className="w-6 h-6 text-brand-accent" /> Fotos del sitio</h1>
        <p className="text-sm text-slate-600">Cambia cualquier foto de la página web sin tocar código. JPG, PNG o WEBP de hasta 10 MB.</p>
      </div>
      <SiteTabs current="images" />
      <div aria-live="polite" className="sticky top-2 z-20 space-y-2 empty:hidden" data-image-messages>
        <SuccessAlert message={notice} />
        {warning && <p role="status" data-image-small className="rounded-lg bg-amber-50 border border-amber-200 px-4 py-3 text-sm text-amber-800">{warning}</p>}
        <ErrorAlert message={error} />
      </div>
      {!data && !error && <Loader2 className="animate-spin text-slate-500" aria-label="Cargando" />}

      <input ref={input} type="file" accept={TYPES.join(',')} className="hidden" data-image-input onChange={(e) => { if (target) upload(target, e.target.files?.[0]); e.target.value = ''; }} />

      {data?.groups.map((group) => (
        <section key={group.key} className="space-y-3" data-image-group={group.key}>
          <SectionTitle>{group.title}</SectionTitle>
          {group.hint && <p className="text-sm text-slate-600">{group.hint}</p>}
          <ul className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
            {data.items.filter((item) => item.group === group.key).map((item) => (
              <li key={item.slot} data-image-slot={item.slot} className="bg-white rounded-3xl border border-slate-200 overflow-hidden flex flex-col">
                <div className="aspect-[4/3] bg-slate-100 flex items-center justify-center">
                  {busy === item.slot ? <Loader2 className="animate-spin text-slate-500" aria-label="Guardando" />
                    : item.url ? <SiteImage image={item} sizes="(min-width: 1280px) 20rem, (min-width: 640px) 50vw, 100vw" className={`w-full h-full ${item.kind === 'drawing' ? 'object-contain p-4' : ''}`} />
                    : <span className="text-sm text-slate-600">Sin foto</span>}
                </div>
                <div className="p-4 flex flex-col gap-3 flex-1">
                  <div className="space-y-0.5">
                    <div className="flex items-start justify-between gap-2">
                      <h2 className="text-sm font-semibold text-slate-800">{item.label}</h2>
                      {item.custom && <Badge tone="bg-emerald-50 text-emerald-700" nowrap>Cambiada</Badge>}
                    </div>
                    <p className="text-xs text-slate-600">{item.place}</p>
                    <p className="text-xs text-slate-500">Mejor de {item.min_width} × {item.min_height} px o más.</p>
                  </div>
                  <div className="flex flex-wrap gap-2 mt-auto">
                    <button type="button" data-image-change disabled={busy !== null} onClick={() => { setTarget(item); input.current?.click(); }} className={`${button} border-brand text-brand-ink hover:bg-brand-tint`}><ImagePlus size={14} /> Cambiar foto</button>
                    {item.custom && <button type="button" data-image-frame disabled={busy !== null} onClick={() => setFraming(item)} className={`${button} border-slate-200 text-slate-700 hover:bg-slate-50`}><Crop size={14} /> Encuadre</button>}
                    {item.custom && <button type="button" data-image-restore disabled={busy !== null} onClick={() => setRestoring(item)} className={`${button} border-slate-200 text-slate-700 hover:bg-slate-50`}><RotateCcw size={14} /> Volver a la original</button>}
                  </div>
                </div>
              </li>
            ))}
          </ul>
        </section>
      ))}

      {framing && <FrameDrawer key={framing.slot} item={framing} onClose={() => setFraming(null)} onSaved={(item) => { clean(); replace(item); setFraming(null); setNotice(`Guardaste el encuadre de «${item.label}».`); }} />}

      <AppModal
        isOpen={restoring !== null}
        type="confirm"
        variant="danger"
        title="¿Volver a la original?"
        message={`Se borra la foto que subiste en «${restoring?.label ?? ''}», con su encuadre y su descripción.`}
        confirmText="Volver a la original"
        cancelText="Cancelar"
        isLoading={busy !== null}
        onConfirm={restore}
        onClose={() => setRestoring(null)}
      />
    </div>
  );
}

function FrameDrawer({ item, onClose, onSaved }: { item: Item; onClose: () => void; onSaved: (item: Item) => void }) {
  const [focus, setFocus] = useState({ x: item.focus_x, y: item.focus_y });
  const [alt, setAlt] = useState(item.alt ?? '');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const shown = { ...item, focus_x: focus.x, focus_y: focus.y };

  const point = (e: React.PointerEvent<HTMLDivElement>) => {
    const box = e.currentTarget.getBoundingClientRect();
    setFocus({ x: limit(((e.clientX - box.left) / box.width) * 100), y: limit(((e.clientY - box.top) / box.height) * 100) });
  };

  const move = (e: React.KeyboardEvent) => {
    const step = { ArrowLeft: [-2, 0], ArrowRight: [2, 0], ArrowUp: [0, -2], ArrowDown: [0, 2] }[e.key];
    if (!step) return;
    e.preventDefault();
    setFocus((current) => ({ x: limit(current.x + step[0]), y: limit(current.y + step[1]) }));
  };

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      setSaving(true);
      setError('');
      const res = await api.put<Item>(`/admin/site/images/${item.slot}`, { focus_x: focus.x, focus_y: focus.y, alt: alt.trim() || null });
      onSaved(res.data);
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar el encuadre.'));
      setSaving(false);
    }
  };

  return (
    <FormDrawer isOpen onClose={onClose} title="Encuadre de la foto" subtitle={item.label} icon={<Crop size={18} />}>
      <form onSubmit={save} className="space-y-5" data-frame-drawer={item.slot}>
        <ErrorAlert message={error} />
        <div className="space-y-2">
          <p className="text-sm text-slate-700">Toca lo más importante de la foto. Esa parte siempre se verá, aunque la foto se recorte.</p>
          <div
            role="slider"
            tabIndex={0}
            aria-label="Punto importante de la foto"
            aria-valuenow={focus.x}
            aria-valuetext={`${focus.x} % desde la izquierda y ${focus.y} % desde arriba`}
            className="relative w-fit max-w-full mx-auto cursor-crosshair touch-none select-none"
            onKeyDown={move}
            onPointerDown={(e) => { e.currentTarget.setPointerCapture(e.pointerId); point(e); }}
            onPointerMove={(e) => { if (e.currentTarget.hasPointerCapture(e.pointerId)) point(e); }}
            data-focus-area
          >
            <img src={item.url ?? undefined} alt="" draggable={false} className="block max-w-full max-h-72 rounded-lg" />
            <span className="absolute w-8 h-8 -ml-4 -mt-4 rounded-full border-[3px] border-pure bg-black/25 ring-2 ring-black/50 pointer-events-none" style={{ left: `${focus.x}%`, top: `${focus.y}%` }} />
          </div>
        </div>

        <div className="flex items-end justify-center gap-5" data-frame-previews>
          <figure className="space-y-1.5 min-w-0">
            <SiteImage image={shown} sizes="20rem" className="w-64 max-w-full aspect-[16/9] rounded-lg border border-slate-200" data-preview="computer" />
            <figcaption className="text-xs text-slate-600 text-center">Computadora</figcaption>
          </figure>
          <figure className="space-y-1.5 shrink-0">
            <SiteImage image={shown} sizes="10rem" className="w-24 aspect-[4/5] rounded-lg border border-slate-200" data-preview="phone" />
            <figcaption className="text-xs text-slate-600 text-center">Celular</figcaption>
          </figure>
        </div>

        <div>
          <label className={labelClass} htmlFor="image-alt">Descripción (opcional)</label>
          <input id="image-alt" maxLength={160} value={alt} onChange={(e) => setAlt(e.target.value)} className={inputClass} placeholder="Ej. Estilista peinando a una clienta" />
          <p className="text-xs text-slate-500 mt-1">La leen los lectores de pantalla y los buscadores. Vacía, la foto se toma como decoración.</p>
        </div>

        <DrawerFooter look="modern" onCancel={onClose} saving={saving} submitLabel="Guardar" submitData={{ 'data-save-frame': true }} />
      </form>
    </FormDrawer>
  );
}
