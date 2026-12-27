'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { AlertTriangle, ArrowLeft, CheckCircle2, ExternalLink, Eye, ImagePlus, Loader2, Sparkles, Trash2 } from 'lucide-react';
import type { SitioSchemas } from '@/types/panel';
import { api } from '@/lib/axios';
import DateField from '@/app/components/common/DateField';
import TimeField from '@/app/components/common/TimeField';
import RichTextEditor from '@/app/components/common/RichTextEditor';
import Select from '@/app/components/common/Select';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import { EMPTY_POST, liveWarnings, slugify, type PostForm } from './blogForm';
import { TextInput, plainButton, primaryButton } from './siteForm';

type Editor = SitioSchemas['PostEditorData'];
type Post = SitioSchemas['AdminPost'];
type State = 'draft' | 'scheduled' | 'published';

export const AUTOSAVE_MS = 20000;

const LIMA = 'America/Lima';
const limaDay = (iso: string) => new Date(iso).toLocaleDateString('en-CA', { timeZone: LIMA });
const limaTime = (iso: string) => new Date(iso).toLocaleTimeString('en-GB', { timeZone: LIMA, hour: '2-digit', minute: '2-digit' });
const LINKS = [{ token: '/register', label: 'Empieza gratis' }, { token: '/precios', label: 'Precios' }, { token: '/rubros', label: 'Rubros' }, { token: '/demostracion', label: 'Demostración' }, { token: '/blog', label: 'Blog' }];

function formOf(post: Post): PostForm {
  const source = post.revision ?? post;
  return { title: source.title ?? '', slug: source.slug ?? '', excerpt: source.excerpt ?? '', body: source.body ?? '', business_type: source.business_type ?? '', seo_title: source.seo_title ?? '', seo_description: source.seo_description ?? '', author: source.author ?? '', keyword: source.keyword ?? '', status: post.status };
}

export default function BlogEditor({ id }: { id: string | null }) {
  const router = useRouter();
  const idea = useSearchParams().get('idea');
  const [post, setPost] = useState<Post | null>(null);
  const [form, setForm] = useState<PostForm>(EMPTY_POST);
  const [types, setTypes] = useState<Editor['business_types']>([]);
  const [ai, setAi] = useState(false);
  const [token, setToken] = useState('');
  const [state, setState] = useState<State>('draft');
  const [day, setDay] = useState('');
  const [time, setTime] = useState('09:00');
  const [slugTouched, setSlugTouched] = useState(false);
  const [ready, setReady] = useState(id === null);
  const [dirty, setDirty] = useState(false);
  const [busy, setBusy] = useState(false);
  const [saved, setSaved] = useState('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [doubts, setDoubts] = useState<string[]>([]);
  const [removing, setRemoving] = useState(false);
  const [asking, setAsking] = useState(false);
  const [topic, setTopic] = useState('');
  const [aiError, setAiError] = useState('');
  const fileRef = useRef<HTMLInputElement>(null);
  const formRef = useRef(form);
  const postRef = useRef<Post | null>(null);
  const running = useRef<Promise<Editor | null> | null>(null);
  useEffect(() => { formRef.current = form; }, [form]);

  const take = useCallback((data: Editor, fill: boolean) => {
    postRef.current = data.item;
    setPost(data.item);
    setTypes(data.business_types);
    setAi(data.ai);
    setToken(data.token);
    if (!fill) return;
    setForm(formOf(data.item));
    setSlugTouched(data.item.title !== 'Artículo sin título');
    setState(data.item.state ?? data.item.status);
    if (data.item.state === 'scheduled' && data.item.published_at) {
      setDay(limaDay(data.item.published_at));
      setTime(limaTime(data.item.published_at));
    }
    setDirty(false);
    setReady(true);
  }, []);

  useEffect(() => {
    if (id) {
      try {
        const kept = sessionStorage.getItem(`blog-doubts:${id}`);
        if (kept) setDoubts(JSON.parse(kept));
      } catch {}
      api.get<Editor>(`/admin/web/posts/${id}`).then((res) => take(res.data, true)).catch((err) => setError(apiError(err, 'No se pudo cargar el artículo.')));
      return;
    }
    api.get<SitioSchemas['BlogIdeasData']>('/admin/web/blog-ideas').then((res) => {
      setTypes(res.data.business_types);
      setAi(res.data.ai);
      const chosen = res.data.items.find((item) => item.id === idea);
      if (chosen) {
        setTopic(chosen.topic);
        setForm((old) => (old.title ? old : { ...old, title: chosen.topic, slug: slugify(chosen.keyword || chosen.topic), keyword: chosen.keyword ?? '', business_type: chosen.business_type ?? '' }));
        setDirty(true);
      }
    }).catch((err) => setError(apiError(err, 'No se pudo preparar el artículo.')));
  }, [id, idea, take]);

  const edit = (values: Partial<PostForm>) => {
    setForm((old) => ({ ...old, ...values }));
    setDirty(true);
    setNotice('');
  };

  const autosave = useCallback(async (): Promise<Editor | null> => {
    if (running.current) return running.current;
    const sent = formRef.current;
    const { status: _status, business_type, ...rest } = sent;
    const values = { ...rest, business_type: business_type || null };
    running.current = (async () => {
      try {
        const before = postRef.current;
        const res = before ? await api.put<Editor>(`/admin/web/posts/${before.id}/autosave`, values) : await api.post<Editor>('/admin/web/posts/autosave', values);
        take(res.data, false);
        if (!before) window.history.replaceState(null, '', `/admin/blog/${res.data.item.id}`);
        if (formRef.current === sent) setDirty(false);
        setSaved(new Date().toLocaleTimeString('es-PE', { hour: 'numeric', minute: '2-digit' }));
        return res.data;
      } catch (err) {
        setError(apiError(err, 'No se pudo guardar solo. Tu texto sigue aquí: vuelve a intentarlo.'));
        return null;
      } finally {
        running.current = null;
      }
    })();
    return running.current;
  }, [take]);

  useEffect(() => {
    if (!ready || !dirty || busy) return;
    const timer = setInterval(() => { void autosave(); }, AUTOSAVE_MS);
    return () => clearInterval(timer);
  }, [ready, dirty, busy, autosave]);

  useEffect(() => {
    if (!dirty) return;
    const warn = (event: BeforeUnloadEvent) => event.preventDefault();
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [dirty]);

  const save = async () => {
    try {
      setBusy(true);
      setError('');
      setNotice('');
      await running.current;
      const before = postRef.current;
      const payload = { ...form, business_type: form.business_type || null, status: state === 'draft' ? 'draft' : 'published', published_at: state === 'scheduled' ? `${day}T${time}:00-05:00` : null };
      const res = before ? await api.put<SitioSchemas['AdminPostItem']>(`/admin/web/posts/${before.id}`, payload) : await api.post<SitioSchemas['AdminPostItem']>('/admin/web/posts', payload);
      take((await api.get<Editor>(`/admin/web/posts/${res.data.item.id}`)).data, true);
      if (!before) window.history.replaceState(null, '', `/admin/blog/${res.data.item.id}`);
      setNotice(state === 'draft' ? 'Borrador guardado: no se ve en el sitio.' : state === 'scheduled' ? `Programado: sale solo el ${new Date(`${day}T12:00:00Z`).toLocaleDateString('es-PE', { day: 'numeric', month: 'long', timeZone: 'UTC' })} a las ${time}.` : 'Artículo publicado: ya se ve en el blog.');
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar el artículo.'));
    } finally {
      setBusy(false);
    }
  };

  const preview = async () => {
    const tab = window.open('', '_blank');
    const data = dirty || !postRef.current ? await autosave() : null;
    const key = data?.token ?? token;
    if (key && tab) tab.location.href = `/vista-previa/${key}`;
    else tab?.close();
  };

  const upload = async (file?: File) => {
    if (!file) return;
    try {
      setBusy(true);
      setError('');
      const target = postRef.current ?? (await autosave())?.item;
      if (!target) return;
      const data = new FormData();
      data.append('file', file);
      const res = await api.post<SitioSchemas['AdminPostItem']>(`/admin/web/posts/${target.id}/cover`, data, { headers: { 'Content-Type': 'multipart/form-data' } });
      postRef.current = res.data.item;
      setPost(res.data.item);
    } catch (err) {
      setError(apiError(err, 'No se pudo subir la portada.'));
    } finally {
      setBusy(false);
      if (fileRef.current) fileRef.current.value = '';
    }
  };

  const act = async (run: () => Promise<void>, fallback: string) => {
    try {
      setBusy(true);
      setError('');
      await run();
    } catch (err) {
      setError(apiError(err, fallback));
    } finally {
      setBusy(false);
    }
  };

  const removeCover = () => act(async () => {
    const res = await api.delete<SitioSchemas['AdminPostItem']>(`/admin/web/posts/${post!.id}/cover`);
    postRef.current = res.data.item;
    setPost(res.data.item);
  }, 'No se pudo quitar la portada.');

  const discard = () => act(async () => {
    await running.current;
    take((await api.delete<Editor>(`/admin/web/posts/${post!.id}/revision`)).data, true);
    setNotice('Cambios descartados: volviste a lo publicado.');
  }, 'No se pudieron descartar los cambios.');

  const remove = () => act(async () => {
    await running.current;
    if (postRef.current) await api.delete(`/admin/web/posts/${postRef.current.id}`);
    setDirty(false);
    router.push('/admin/blog');
  }, 'No se pudo eliminar el artículo.');

  const write = async (event: React.FormEvent) => {
    event.preventDefault();
    try {
      setBusy(true);
      setAiError('');
      const res = await api.post<SitioSchemas['WrittenPost']>('/admin/web/posts/ai', { topic, business_type: form.business_type || null, keyword: form.keyword || null });
      try { sessionStorage.setItem(`blog-doubts:${res.data.item.id}`, JSON.stringify(res.data.doubts)); } catch {}
      router.push(`/admin/blog/${res.data.item.id}`);
    } catch (err) {
      setAiError(apiError(err, 'No se pudo escribir el borrador.'));
      setBusy(false);
    }
  };

  const uploadImage = async (file: File) => {
    const data = new FormData();
    data.append('file', file);
    return (await api.post<{ url: string }>('/admin/web/images', data, { headers: { 'Content-Type': 'multipart/form-data' } })).data.url;
  };

  if (!ready) return <div className="space-y-3"><Link href="/admin/blog" className="inline-flex items-center gap-1.5 font-semibold text-brand-ink"><ArrowLeft size={16} /> Volver al blog</Link><ErrorAlert message={error} />{!error && <Loader2 className="animate-spin text-slate-500" />}</div>;

  const live = post?.state === 'published';
  const warnings = liveWarnings(form, Boolean(post?.cover_url), true);
  const empty = form.title.trim().length < 5 || !form.body.replace(/<[^>]+>/g, '').trim();
  const card = 'rounded-2xl border border-slate-200 bg-white p-5 space-y-4';

  return (
    <div className="space-y-5 pb-16 font-sans" data-post-editor={post?.id ?? 'nuevo'}>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <Link href="/admin/blog" onClick={() => { if (dirty) void autosave(); }} className="inline-flex min-h-11 items-center gap-1.5 font-semibold text-brand-ink hover:underline"><ArrowLeft size={16} /> Volver al blog</Link>
        <div className="flex flex-wrap items-center gap-2"><span role="status" className="text-[13px] text-slate-600" data-post-saved>{dirty ? 'Cambios sin guardar' : saved ? `Guardado a las ${saved}` : ''}</span><button type="button" disabled={busy} onClick={() => void preview()} className={plainButton}><Eye size={16} /> Vista previa</button>{live && <a href={`/blog/${post?.slug}`} target="_blank" rel="noopener noreferrer" className={plainButton}><ExternalLink size={15} /> Ver en el sitio</a>}</div>
      </div>
      <h1 className="text-2xl font-black text-brand-ink tracking-tight">{post ? 'Editar artículo' : 'Nuevo artículo'}</h1>
      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />
      {post?.revision && <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-post-revision><span>Hay cambios guardados aparte. El sitio sigue mostrando la versión publicada hasta que pulses «Actualizar».</span><button type="button" disabled={busy} onClick={() => void discard()} className="min-h-10 font-semibold underline underline-offset-4 cursor-pointer">Descartar cambios</button></div>}
      {doubts.length > 0 && <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-post-doubts><p className="font-semibold">Revisa estas partes antes de publicar: la inteligencia artificial puede equivocarse.</p><ul className="mt-1.5 list-disc space-y-1 pl-5">{doubts.map((doubt) => <li key={doubt}>{doubt}</li>)}</ul></div>}

      <div className="grid grid-cols-1 xl:grid-cols-[minmax(0,1fr)_22rem] gap-6 items-start">
        <div className={card}>
          <div><label className={labelClass} htmlFor="post-title">Título</label><input id="post-title" maxLength={160} value={form.title} onChange={(e) => edit({ title: e.target.value, ...(slugTouched ? {} : { slug: slugify(e.target.value) }) })} className={`${inputClass} text-lg font-semibold`} /></div>
          <TextInput label="Resumen" value={form.excerpt} onChange={(excerpt) => edit({ excerpt })} max={300} area hint="Es lo que se lee en la lista del blog" />
          <div className="flex flex-wrap items-center gap-3"><button type="button" disabled={busy || !ai} onClick={() => { setTopic(topic || form.title); setAsking(true); }} className={plainButton}><Sparkles size={16} /> Que la IA proponga un borrador</button>{!ai && <span className="text-[13px] text-slate-600">Falta conectar la inteligencia artificial en Configuración.</span>}</div>
          <div><span className={labelClass}>Contenido</span><RichTextEditor value={form.body} onChange={(body) => { if (body !== formRef.current.body) edit({ body }); }} minHeight={420} sitePaths onImageUpload={uploadImage} linkVariables={LINKS} /></div>
        </div>

        <div className="space-y-5 min-w-0">
          <section className={card} data-post-publish>
            <h2 className="font-semibold text-brand-ink">Publicación</h2>
            <div><span className={labelClass}>Estado</span><Select ariaLabel="Estado" value={state} onChange={(e) => { setState(String(e.target.value) as State); setDirty(true); }} options={[{ value: 'draft', label: 'Borrador' }, { value: 'scheduled', label: 'Programado' }, { value: 'published', label: 'Publicado' }]} /></div>
            {state === 'scheduled' && <div className="grid grid-cols-2 gap-2"><div><span className={labelClass}>Fecha</span><DateField ariaLabel="Fecha de publicación" value={day} onChange={setDay} min={limaDay(new Date().toISOString())} /></div><div><span className={labelClass}>Hora</span><TimeField ariaLabel="Hora de publicación" value={time} onChange={setTime} /></div></div>}
            <div><span className={labelClass}>Rubro</span><Select ariaLabel="Rubro" value={form.business_type} onChange={(e) => edit({ business_type: String(e.target.value ?? '') })} options={types} placeholder="Para todos los rubros" /></div>
            <TextInput label="Autor (opcional)" value={form.author} onChange={(author) => edit({ author })} max={150} />
            <button type="button" data-post-save disabled={busy || empty || (state === 'scheduled' && (!day || !time))} onClick={() => void save()} className={`${primaryButton} w-full`}>{busy && <Loader2 size={16} className="animate-spin" />} {state === 'draft' ? 'Guardar borrador' : state === 'scheduled' ? 'Programar' : live ? 'Actualizar' : 'Publicar'}</button>
            {empty && <p className="text-[13px] text-slate-600">Escribe el título y el contenido para guardar.</p>}
            {post && <button type="button" disabled={busy} onClick={() => setRemoving(true)} className="inline-flex min-h-10 items-center gap-1.5 text-sm font-semibold text-rose-700 hover:underline cursor-pointer"><Trash2 size={15} /> Eliminar</button>}
          </section>
          <section className={card} data-post-cover>
            <h2 className="font-semibold text-brand-ink">Portada</h2>
            {post?.cover_url && <img src={post.cover_url} alt="" className="aspect-[1200/630] w-full rounded-xl object-cover" />}
            <input ref={fileRef} type="file" accept="image/png,image/jpeg,image/webp" className="hidden" onChange={(e) => void upload(e.target.files?.[0])} />
            <div className="flex flex-wrap gap-2"><button type="button" disabled={busy} onClick={() => fileRef.current?.click()} className={plainButton}><ImagePlus size={16} /> {post?.cover_url ? 'Cambiar' : 'Subir foto'}</button>{post?.cover_url && <button type="button" disabled={busy} onClick={() => void removeCover()} className={plainButton}>Quitar</button>}</div>
            <p className="text-[13px] text-slate-600">PNG, JPG o WEBP de hasta 3 MB. Sin foto propia se usa la del rubro.</p>
          </section>
          <section className={card} data-seo-box>
            <h2 className="font-semibold text-brand-ink">Google</h2>
            <TextInput label="Palabra clave" value={form.keyword} onChange={(keyword) => edit({ keyword })} max={80} hint="Lo que alguien escribiría en Google" />
            <TextInput label="Título para Google" value={form.seo_title} onChange={(seo_title) => edit({ seo_title })} max={120} hint="Mejor hasta 65" />
            <TextInput label="Descripción para Google" value={form.seo_description} onChange={(seo_description) => edit({ seo_description })} max={300} area hint="Mejor hasta 160" />
            <div><label className={labelClass} htmlFor="post-slug">Dirección</label><input id="post-slug" maxLength={80} value={form.slug} onChange={(e) => { setSlugTouched(true); edit({ slug: slugify(e.target.value) }); }} className={inputClass} /></div>
            <div className="min-w-0 rounded-xl border border-slate-200 p-3"><span className="block truncate text-[13px] text-slate-600">/blog/{form.slug || 'direccion'}</span><span className="block truncate font-semibold text-brand-accent">{form.seo_title || form.title || 'Título del artículo'}</span><span className="block text-[13px] text-slate-600 line-clamp-2">{form.seo_description || form.excerpt || 'Descripción del artículo.'}</span></div>
            {warnings.length ? <ul className="space-y-1.5" data-seo-live>{warnings.map((warning) => <li key={warning} className="flex items-start gap-1.5 text-[13px] text-amber-800"><AlertTriangle size={14} className="mt-0.5 shrink-0" aria-hidden="true" /> {warning}</li>)}</ul> : <p className="flex items-center gap-1.5 text-sm text-emerald-700"><CheckCircle2 size={16} aria-hidden="true" /> Listo para Google</p>}
          </section>
        </div>
      </div>

      {asking && (
        <FormDrawer isOpen onClose={() => setAsking(false)} title="Borrador con inteligencia artificial" subtitle="Crea un artículo nuevo en borrador; no cambia el que tienes abierto">
          <form onSubmit={write} className="space-y-4" data-post-ai>
            <TextInput label="De qué quieres que trate" value={topic} onChange={setTopic} max={300} area />
            <div><span className={labelClass}>Rubro</span><Select ariaLabel="Rubro del borrador" value={form.business_type} onChange={(e) => edit({ business_type: String(e.target.value ?? '') })} options={types} placeholder="Para todos los rubros" /></div>
            <p className="text-sm text-slate-600">Siempre queda como borrador. Léelo y corrígelo antes de publicarlo.</p>
            <ErrorAlert message={aiError} />
            <button type="submit" disabled={busy || topic.trim().length < 5} className={`${primaryButton} w-full`}>{busy && <Loader2 size={16} className="animate-spin" />} {busy ? 'Escribiendo…' : 'Proponer borrador'}</button>
          </form>
        </FormDrawer>
      )}
      <AppModal isOpen={removing} type="confirm" variant="danger" title="¿Eliminar el artículo?" message={`«${form.title || 'Sin título'}» se borra y no se puede recuperar.`} confirmText="Eliminar" cancelText="Cancelar" onConfirm={() => void remove()} onClose={() => setRemoving(false)} isLoading={busy} />
    </div>
  );
}
