'use client';

import { useEffect, useRef, useState } from 'react';
import Link from 'next/link';
import { ExternalLink, ImagePlus, Loader2, Plus, RotateCcw, Trash2 } from 'lucide-react';
import { api } from '@/lib/axios';
import { usePlatform } from '@/hooks/usePlatform';
import { PRODUCT_LOGO } from '@/lib/brand';
import BackLink from '@/app/components/common/BackLink';
import SectionTitle from '@/app/components/common/SectionTitle';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import SeoPreview from './SeoPreview';

import type { SitioSchemas } from '@/types/panel';
type Data = SitioSchemas['RubroPageData'];
type Values = SitioSchemas['RubroPageValues'];

const card = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5 sm:p-6 space-y-4';

function Text({ id, label, value, onChange, max, rows, placeholder, hint }: { id: string; label: string; value: string | null; onChange: (v: string) => void; max: number; rows?: number; placeholder?: string; hint?: string }) {
  const length = (value ?? '').length;
  const props = { id, maxLength: max, value: value ?? '', className: inputClass, placeholder };
  return (
    <div>
      <label className={labelClass} htmlFor={id}>{label}</label>
      {rows ? <textarea {...props} rows={rows} onChange={(e) => onChange(e.target.value)} /> : <input {...props} onChange={(e) => onChange(e.target.value)} />}
      <p className="text-xs text-slate-500 mt-1 flex justify-between gap-3"><span>{hint}</span><span className={length > max * 0.95 ? 'text-amber-700 font-semibold' : ''}>{length}/{max}</span></p>
    </div>
  );
}

interface PairsProps<A extends string, B extends string> {
  title: string;
  hint: string;
  items: Record<A | B, string>[];
  keys: [A, B];
  labels: [string, string];
  max: number;
  limits: [number, number];
  long?: boolean;
  onChange: (items: Record<A | B, string>[]) => void;
}

function Pairs<A extends string, B extends string>({ title, hint, items, keys: [a, b], labels, max, limits, long, onChange }: PairsProps<A, B>) {
  const change = (index: number, key: A | B, value: string) => onChange(items.map((item, i) => (i === index ? { ...item, [key]: value } : item)));
  return (
    <section className={card} data-rubro-list={a}>
      <div className="flex items-center justify-between gap-3">
        <SectionTitle>{title}</SectionTitle>
        <button type="button" disabled={items.length >= max} onClick={() => onChange([...items, { [a]: '', [b]: '' } as Record<A | B, string>])} className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-slate-700 border border-slate-200 rounded-lg hover:bg-slate-50 disabled:opacity-50 cursor-pointer"><Plus size={14} /> Agregar</button>
      </div>
      <p className="text-xs text-slate-500">{items.length === 0 ? 'Vacío: la página no muestra esta sección.' : hint}</p>
      {items.map((item, index) => (
        <div key={index} className="flex gap-2 items-start">
          <div className={`flex-1 min-w-0 grid grid-cols-1 gap-2 ${long ? '' : 'md:grid-cols-2'}`}>
            <input aria-label={`${labels[0]} ${index + 1}`} placeholder={labels[0]} maxLength={limits[0]} value={item[a]} onChange={(e) => change(index, a, e.target.value)} className={inputClass} />
            <textarea aria-label={`${labels[1]} ${index + 1}`} placeholder={labels[1]} rows={long ? 2 : 1} maxLength={limits[1]} value={item[b]} onChange={(e) => change(index, b, e.target.value)} className={inputClass} />
          </div>
          <button type="button" aria-label={`Quitar ${labels[0].toLowerCase()} ${index + 1}`} onClick={() => onChange(items.filter((_, i) => i !== index))} className="p-2 rounded-lg text-slate-500 hover:text-rose-600 hover:bg-rose-50 cursor-pointer shrink-0"><Trash2 size={15} /></button>
        </div>
      ))}
    </section>
  );
}

export default function RubroPageEditor({ slug }: { slug: string }) {
  const { platform: { product_name } } = usePlatform();
  const [data, setData] = useState<Data | null>(null);
  const [values, setValues] = useState<Values | null>(null);
  const [busy, setBusy] = useState(false);
  const [dirty, setDirty] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [restoring, setRestoring] = useState(false);
  const [origin, setOrigin] = useState('');
  const fileRef = useRef<HTMLInputElement>(null);
  const base = `/admin/web/rubros/${slug}`;

  useEffect(() => {
    setOrigin(window.location.origin);
    api.get<Data>(base).then((res) => { setData(res.data); setValues(res.data.values); }).catch((err) => setError(apiError(err, 'No se pudo cargar la página del rubro.')));
  }, [base]);

  const back = <BackLink href="/admin/site">Sitio web</BackLink>;

  if (!data || !values) return <div className="space-y-3">{back}<ErrorAlert message={error} />{!error && <Loader2 className="animate-spin text-slate-500" />}</div>;

  const set = <K extends keyof Values>(key: K, value: Values[K]) => {
    setValues({ ...values, [key]: value });
    setDirty(true);
    setNotice('');
  };

  const run = async (action: () => Promise<{ data: Data }>, done: string, fail: string, keepDraft = false) => {
    try {
      setBusy(true);
      setError('');
      const res = await action();
      setData(res.data);
      if (!keepDraft) {
        setValues(res.data.values);
        setDirty(false);
      }
      setNotice(done);
    } catch (err) {
      setNotice('');
      setError(apiError(err, fail));
    } finally {
      setBusy(false);
      setRestoring(false);
    }
  };

  const save = () => run(() => api.put<Data>(base, {
    ...values,
    canonical: values.canonical?.trim() || null,
    pains: values.pains.filter((item) => item.before.trim() || item.after.trim()),
    feats: values.feats.filter((item) => item.title.trim() || item.text.trim()),
    faq: values.faq.filter((item) => item.q.trim() || item.a.trim()),
  }), 'Listo: la página ya muestra los cambios (puede tardar hasta un minuto en verse).', 'No se pudo guardar la página.');

  const upload = (file: File | undefined) => {
    if (!file) return;
    const form = new FormData();
    form.append('file', file);
    run(() => api.post<Data>(`${base}/image`, form, { headers: { 'Content-Type': 'multipart/form-data' } }), 'Imagen guardada.', 'No se pudo subir la imagen.', true).finally(() => { if (fileRef.current) fileRef.current.value = ''; });
  };

  return (
    <div className="space-y-5 pb-24 font-sans" data-rubro-page={slug}>
      {back}
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-2xl font-black text-brand-ink tracking-tight">Página de {data.rubro.name}</h1>
          <p className="text-sm text-slate-500 font-medium">Lo que lee en el sitio quien tiene este tipo de negocio. Los servicios de ejemplo y la ficha salen de <Link href="/admin/business-types" className="font-semibold text-brand-accent hover:text-brand-ink">Rubros</Link>; los testimonios, de <Link href="/admin/site" className="font-semibold text-brand-accent hover:text-brand-ink">Sitio web</Link>.</p>
        </div>
        <div className="flex flex-wrap gap-2">
          {data.rubro.edited && <button type="button" disabled={busy} onClick={() => setRestoring(true)} className="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-semibold text-slate-700 border border-slate-200 rounded-xl hover:bg-slate-50 bg-white cursor-pointer disabled:opacity-50"><RotateCcw size={15} /> Textos originales</button>}
          <a href={`/rubros/${slug}`} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-semibold text-slate-700 border border-slate-200 rounded-xl hover:bg-slate-50 bg-white"><ExternalLink size={15} /> Ver la página</a>
        </div>
      </div>

      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />

      <section className={card}>
        <SectionTitle>Encabezado</SectionTitle>
        <Text id="rubro-h1" label="Título de la página" value={values.h1} onChange={(v) => set('h1', v)} max={120} />
        <Text id="rubro-sub" label="Descripción" value={values.sub} onChange={(v) => set('sub', v)} max={400} rows={3} />
        <div className="md:max-w-sm">
          <label className={labelClass}>Plan recomendado</label>
          <Select ariaLabel="Plan recomendado" value={values.plan ?? ''} onChange={(e) => set('plan', String(e.target.value ?? '') || null)} options={data.plans} placeholder="Ninguno" clearable />
        </div>
      </section>

      <section className={card} data-rubro-image>
        <SectionTitle>Imagen</SectionTitle>
        <p className="text-xs text-slate-500">Se ve junto al título y cuando alguien comparte la página. PNG, JPG o WEBP de hasta 10 MB; mejor de 1200×900 px o más. Se guarda al elegirla. El encuadre se ajusta en <Link href="/admin/site/images" className="font-semibold text-brand-accent hover:text-brand-ink">Fotos del sitio</Link>.</p>
        {data.image_url && <img src={data.image_url} alt="" className="w-full max-w-md aspect-[1200/630] object-cover rounded-xl border border-slate-200" />}
        <div className="flex flex-wrap gap-2">
          <input ref={fileRef} type="file" aria-label="Imagen de la página" accept="image/png,image/jpeg,image/webp" className="hidden" onChange={(e) => upload(e.target.files?.[0])} />
          <button type="button" disabled={busy} onClick={() => fileRef.current?.click()} className="inline-flex items-center gap-1.5 px-3 py-2 text-xs font-semibold text-slate-700 border border-slate-200 rounded-lg hover:bg-slate-50 cursor-pointer disabled:opacity-50"><ImagePlus size={14} /> {data.image_url ? 'Cambiar imagen' : 'Subir imagen'}</button>
          {data.image_url && <button type="button" disabled={busy} onClick={() => run(() => api.delete<Data>(`${base}/image`), 'Imagen quitada.', 'No se pudo quitar la imagen.', true)} className="px-3 py-2 text-xs font-semibold text-rose-700 hover:bg-rose-50 rounded-lg cursor-pointer disabled:opacity-50">Quitar</button>}
        </div>
      </section>

      <Pairs title="Antes y después" hint="Un problema de todos los días y cómo queda con el sistema." items={values.pains} keys={['before', 'after']} labels={['Antes', 'Ahora']} max={6} limits={[160, 160]} onChange={(v) => set('pains', v)} />
      <Pairs title="Beneficios" hint="Lo que más le sirve a este tipo de negocio." items={values.feats} keys={['title', 'text']} labels={['Beneficio', 'Detalle']} max={9} limits={[80, 240]} onChange={(v) => set('feats', v)} />
      <Pairs title="Preguntas frecuentes" hint="También las lee Google." items={values.faq} keys={['q', 'a']} labels={['Pregunta', 'Respuesta']} max={10} limits={[200, 1000]} long onChange={(v) => set('faq', v)} />

      <section className={card} data-rubro-seo>
        <SectionTitle>Buscadores</SectionTitle>
        <Text id="rubro-seo-title" label="Título en Google" value={values.seo_title} onChange={(v) => set('seo_title', v || null)} max={70} placeholder={data.seo_defaults.title} hint={`Vacío usa el que ves en gris. Al final se agrega «| ${product_name}».`} />
        <Text id="rubro-seo-description" label="Descripción en Google" value={values.seo_description} onChange={(v) => set('seo_description', v || null)} max={160} rows={2} placeholder={data.seo_defaults.description} />
        <Text id="rubro-canonical" label="Dirección oficial (opcional)" value={values.canonical} onChange={(v) => set('canonical', v || null)} max={190} placeholder={`${origin}/rubros/${slug}`} hint="Solo si otra página tiene el mismo contenido y prefieres que Google muestre esa." />
        <div className="flex items-center justify-between gap-3 rounded-xl border border-slate-200 px-4 py-3">
          <span className="text-sm"><span className="block font-semibold text-slate-700">Mostrar en Google</span><span className="block text-xs text-slate-500">Apagado, la página sigue abierta para quien tenga el enlace, pero se pide a los buscadores que no la muestren.</span></span>
          <Switch label="Mostrar en Google" checked={!values.noindex} onChange={(v) => set('noindex', !v)} />
        </div>
        <SeoPreview title={`${values.seo_title || data.seo_defaults.title} | ${product_name}`} description={values.seo_description || data.seo_defaults.description} url={values.canonical || `${origin}/rubros/${slug}`} image={data.image_url ?? PRODUCT_LOGO.share} />
      </section>

      <div className="sticky bottom-3 z-10 flex justify-end">
        <button type="button" data-rubro-save disabled={busy} onClick={save} className={`inline-flex items-center gap-2 px-5 py-2.5 text-sm font-bold rounded-xl shadow-lg cursor-pointer disabled:opacity-50 ${dirty ? 'bg-brand text-white hover:bg-brand-hover' : 'bg-white text-slate-700 border border-slate-200'}`}>
          {busy && <Loader2 size={16} className="animate-spin" />} {dirty ? 'Guardar cambios' : 'Guardado'}
        </button>
      </div>

      <AppModal isOpen={restoring} type="confirm" variant="danger" title="¿Volver a los textos originales?" message="Se pierden los textos que escribiste en esta página. La imagen y los datos para buscadores se quedan como están." confirmText="Volver a los originales" cancelText="Cancelar" onConfirm={() => run(() => api.delete<Data>(`${base}/texts`), 'La página volvió a sus textos originales.', 'No se pudieron recuperar los textos.')} onClose={() => setRestoring(false)} isLoading={busy} />
    </div>
  );
}
