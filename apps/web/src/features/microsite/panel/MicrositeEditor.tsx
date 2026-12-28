'use client';

import { useEffect, useRef, useState } from 'react';
import Link from 'next/link';
import { ArrowDown, ArrowUp, CheckCircle2, Circle, ExternalLink, Loader2, Pencil } from 'lucide-react';
import { api } from '@/lib/axios';
import { previewStyle, resolveColors } from '@/lib/brand';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import LoadFailed from '@/app/components/common/LoadFailed';
import SectionTitle from '@/app/components/common/SectionTitle';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { apiError } from '@/features/appointments/appointments';
import type { PublicInfo } from '@/features/booking/components/PublicBookingPage';
import SiteView from '../SiteView';
import { SECTION_NAMES, visibleSections, type MicrositeData, type SiteConfig, type SiteSectionKey } from '../types';
import ImagePick, { IMAGE_HINT } from './ImagePick';
import { AboutForm, CoverForm, FaqForm, OfferForm, PhotoForm } from './MicrositeDrawers';

export const cardClass = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5 space-y-4';

type Editing = 'cover' | 'offer' | 'about' | 'faq' | `photo:${string}`;
const TITLES: Record<string, string> = { cover: 'Portada', offer: 'Oferta destacada', about: 'Quiénes somos', faq: 'Preguntas frecuentes', photo: 'Descripción de la foto' };
const OPENS: Record<string, Editing> = { cover: 'cover', description: 'cover', about: 'about', faq: 'faq' };
const SCREENS: Partial<Record<SiteSectionKey, { href: string; label: string }>> = {
  team: { href: '/professionals', label: 'Ver' },
  photos: { href: '/marketplace#marketplace-photos', label: 'Agregar' },
  works: { href: '/works', label: 'Ver' },
  reviews: { href: '/surveys', label: 'Ver' },
  packages: { href: '/packages', label: 'Ver' },
};

const today = () => new Date().toLocaleDateString('en-CA');

function previewOffer(offer: SiteConfig['offer']) {
  return offer.on && offer.title?.trim() && (!offer.until || offer.until >= today()) ? { title: offer.title, text: offer.text, until: offer.until, service_id: offer.service_id } : null;
}

export default function MicrositeEditor() {
  const { can, hasModule } = useAuth();
  const vocab = useVocabulary();
  const canEdit = can('settings.edit');
  const canPhotos = can('marketplace.edit');
  const [data, setData] = useState<MicrositeData | null>(null);
  const [draft, setDraft] = useState<SiteConfig | null>(null);
  const [editing, setEditing] = useState<Editing | null>(null);
  const [tab, setTab] = useState<'edit' | 'preview'>('edit');
  const [failed, setFailed] = useState(false);
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [announced, setAnnounced] = useState('');
  const focusOn = useRef<{ key: string; step: number } | null>(null);
  const listRef = useRef<HTMLUListElement>(null);

  const load = () => api.get<MicrositeData>('/microsite').then((res) => { setData(res.data); setDraft(null); setFailed(false); }).catch(() => setFailed(true));

  useEffect(() => { load(); }, []);

  useEffect(() => {
    const target = focusOn.current;
    if (!target || busy) return;
    focusOn.current = null;
    const row = listRef.current?.querySelector(`[data-site-row="${target.key}"]`);
    const wanted = row?.querySelector<HTMLButtonElement>(`[data-move="${target.step}"]:not(:disabled)`) ?? row?.querySelector<HTMLButtonElement>('[data-move]:not(:disabled)');
    wanted?.focus();
  }, [busy, data]);

  if (failed && !data) return <LoadFailed what="tu página" onRetry={load} />;
  if (!data) return <p className="flex items-center gap-2 text-sm text-slate-500"><Loader2 size={15} className="animate-spin" /> Cargando...</p>;

  const info = data.info as unknown as PublicInfo;
  const site = draft ?? data.site;
  const rows = site.sections.filter((section) => section.key !== 'packages' || hasModule('packages'));
  const hidden = site.sections.filter((section) => !rows.includes(section));
  const content = { ...data.preview, about: site.about, faq: site.faq };
  const names: Record<SiteSectionKey, string> = { ...SECTION_NAMES, team: vocab.pros };
  const count: Partial<Record<SiteSectionKey, string>> = {
    about: site.about ? '' : 'Falta escribirlo',
    team: `${data.preview.team.length} con reserva en línea`,
    photos: `${data.photos.length} de ${data.photos_limit}`,
    works: `${data.works_count} ${data.works_count === 1 ? 'publicada' : 'publicadas'}`,
    reviews: `${data.reviews_count} ${data.reviews_count === 1 ? 'visible' : 'visibles'}`,
    packages: data.preview.packages.length ? `${data.preview.packages.length} con venta en línea` : 'Ninguno se vende en línea: actívalo en el paquete y ten el pago en línea encendido',
    faq: site.faq.length ? `${site.faq.length} ${site.faq.length === 1 ? 'pregunta' : 'preguntas'}` : 'Falta escribirlas',
  };

  const saved = (next: MicrositeData | null, message: string) => {
    if (next) setData(next); else load();
    setDraft(null);
    setEditing(null);
    setNotice(message);
    setError('');
  };

  const run = async (key: string, call: () => Promise<{ data: MicrositeData }>, fallback: string) => {
    setBusy(key);
    setError('');
    setNotice('');
    try {
      const res = await call();
      setData(res.data);
      setNotice(res.data.message ?? '');
    } catch (err) {
      setError(apiError(err, fallback));
    } finally {
      setDraft(null);
      setBusy('');
    }
  };

  const saveSections = (sections: SiteConfig['sections'], key: string) => {
    setDraft({ ...site, sections });
    return run(key, () => api.put('/microsite', { sections }), 'No se pudo guardar el orden.');
  };

  const move = (index: number, step: number) => {
    const next = [...rows];
    [next[index], next[index + step]] = [next[index + step], next[index]];
    focusOn.current = { key: rows[index].key, step };
    setAnnounced(`${names[rows[index].key]} pasó al lugar ${index + step + 1} de ${rows.length}.`);
    saveSections([...next, ...hidden], `move-${rows[index].key}`);
  };

  const close = () => { setEditing(null); setDraft(null); };
  const form = { data, onClose: close, onSaved: saved, onDraft: setDraft };
  const edit = (id: Editing, label: string, allowed = canEdit) => allowed && (
    <button type="button" onClick={() => { setNotice(''); setEditing(id); }} className="inline-flex shrink-0 cursor-pointer items-center gap-1 rounded-lg px-2 py-1.5 text-sm font-bold text-brand-accent hover:bg-slate-50 hover:text-brand-ink" aria-label={`Editar ${label}`} data-site-edit={id}><Pencil size={14} /> Editar</button>
  );
  const page = (sections: SiteSectionKey[]) => (
    <div inert style={previewStyle(resolveColors(info.brand), false)} className="theme-scope force-light bg-app text-slate-800">
      <SiteView
        key={data.preview.reviews?.items[0]?.id ?? 'site'}
        preview
        info={info}
        slug={data.slug}
        site={{ ...content, active: true, canonical_url: data.url, schema_type: null, app: null, can_ask_review: site.sections.some((s) => s.key === 'reviews' && s.on), sections, offer: previewOffer(site.offer) }}
        booking={<div className="space-y-3 rounded-2xl border border-slate-200 bg-white p-5"><h2 className="text-lg font-black text-brand-ink">¿Qué servicio necesitas?</h2>{data.services.slice(0, 4).map((service) => <p key={service.id} className="rounded-xl border border-slate-200 px-4 py-3 text-sm font-semibold text-ink">{service.name}</p>)}{data.services.length === 0 && <p className="text-sm text-ink-soft">Todavía no hay servicios con reserva en línea.</p>}</div>}
      />
    </div>
  );
  const part = editing === 'about' || editing === 'faq' ? editing : editing?.startsWith('photo:') ? 'photos' : null;
  const done = data.checklist.filter((item) => item.done).length;

  return (
    <div className="space-y-5" data-microsite-editor>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <h2 className="text-lg font-black text-brand-ink">Mi micrositio</h2>
          <p className="break-all text-sm text-slate-500">{data.url.replace(/^https?:\/\//, '')}</p>
        </div>
        {data.published && <a href={data.url} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 rounded-xl bg-brand px-4 py-2.5 text-sm font-bold text-white hover:bg-brand-hover"><ExternalLink size={15} /> Ver mi página</a>}
      </div>

      {!data.active && <p className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800" data-site-inactive>Puedes preparar tu página desde ahora. Tus {vocab.clients.toLowerCase()} siguen viendo la de siempre hasta que CitasPro360 active las páginas por secciones para tu negocio.</p>}
      {!data.published && <p className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800" data-site-unpublished>Tu página no está publicada: nadie puede verla. <Link href="/settings#pagina" className="font-bold underline">Publicarla</Link></p>}
      {data.published && !data.open && <p className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">Las reservas en línea están cerradas. Tu página se ve, pero nadie puede reservar.</p>}

      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />
      <p className="sr-only" role="status">{announced}</p>

      <div className="flex gap-1 rounded-xl bg-slate-100 p-1 xl:hidden" role="group" aria-label="Qué ver">
        {([['edit', 'Editar'], ['preview', 'Vista previa']] as const).map(([id, label]) => (
          <button key={id} type="button" aria-pressed={tab === id} onClick={() => setTab(id)} className={`flex-1 cursor-pointer rounded-lg px-3 py-2 text-sm font-bold ${tab === id ? 'bg-white text-brand-ink shadow-xs' : 'text-slate-600'}`} data-site-tab={id}>{label}</button>
        ))}
      </div>

      <div className="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_24rem]">
        <div className={`space-y-5 ${tab === 'preview' ? 'hidden xl:block' : ''}`}>
          <section className={cardClass} data-site-progress={data.progress}>
            <div>
              <div className="flex items-baseline justify-between gap-3"><SectionTitle>Tu página está al {data.progress} %</SectionTitle><span className="text-xs text-slate-500">{done} de {data.checklist.length}</span></div>
              <div className="mt-2 h-2 overflow-hidden rounded-full bg-slate-100"><div className="h-full rounded-full bg-[var(--accent)]" style={{ width: `${data.progress}%` }} /></div>
            </div>
            {done < data.checklist.length && (
              <ul className="space-y-1.5 text-sm">
                {data.checklist.map((item) => (
                  <li key={item.key} className="flex items-center gap-2" data-site-check={item.key} data-done={item.done}>
                    {item.done ? <CheckCircle2 size={16} className="shrink-0 text-emerald-600" aria-label="Listo" /> : <Circle size={16} className="shrink-0 text-slate-500" aria-label="Falta" />}
                    {item.done ? <span className="text-slate-500">{item.text}</span>
                      : OPENS[item.key] && canEdit ? <button type="button" onClick={() => setEditing(OPENS[item.key])} className="cursor-pointer text-left font-semibold text-brand-accent hover:text-brand-ink">{item.text}</button>
                        : <Link href={item.href ?? SCREENS[item.key as SiteSectionKey]?.href ?? '#micrositio'} className="font-semibold text-brand-accent hover:text-brand-ink">{item.text}</Link>}
                  </li>
                ))}
              </ul>
            )}
          </section>

          <section className={cardClass}>
            <div><SectionTitle>Qué se muestra</SectionTitle><p className="mt-1 text-xs text-slate-500">Enciende, apaga y ordena. Una sección sin contenido no se ve aunque esté encendida.</p></div>
            <div className="divide-y divide-slate-100 rounded-xl border border-slate-200">
              <div className="flex items-center justify-between gap-3 px-4 py-2.5"><span><b className="block text-sm text-slate-800">Portada</b><span className="text-xs text-slate-500">Nombre, frase y foto. Siempre va primero.</span></span>{edit('cover', 'la portada')}</div>
              <div className="flex items-center justify-between gap-3 px-4 py-2.5"><span><b className="block text-sm text-slate-800">Oferta destacada</b><span className="text-xs text-slate-500">{previewOffer(site.offer) ? site.offer.title : 'No se muestra'}</span></span>{edit('offer', 'la oferta')}</div>
            </div>
            <ul ref={listRef} className="divide-y divide-slate-100 rounded-xl border border-slate-200" data-site-sections>
              {rows.map((section, index) => {
                const screen = SCREENS[section.key];
                return (
                  <li key={section.key} className="space-y-2 px-3 py-2.5" data-site-row={section.key}>
                    <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                      <span className="flex shrink-0">
                        <button type="button" data-move="-1" disabled={!canEdit || busy !== '' || index === 0} aria-label={`Subir ${names[section.key]}`} onClick={() => move(index, -1)} className="cursor-pointer rounded-lg p-1.5 text-slate-600 hover:bg-slate-100 disabled:cursor-default disabled:opacity-30"><ArrowUp size={16} /></button>
                        <button type="button" data-move="1" disabled={!canEdit || busy !== '' || index === rows.length - 1} aria-label={`Bajar ${names[section.key]}`} onClick={() => move(index, 1)} className="cursor-pointer rounded-lg p-1.5 text-slate-600 hover:bg-slate-100 disabled:cursor-default disabled:opacity-30"><ArrowDown size={16} /></button>
                      </span>
                      <span className="min-w-0 flex-1"><b className="block text-sm text-slate-800">{names[section.key]}</b><span className="text-xs text-slate-500">{count[section.key]}</span></span>
                      {(section.key === 'about' || section.key === 'faq') && edit(section.key, names[section.key])}
                      {screen && <Link href={screen.href} aria-label={`${screen.label}: ${names[section.key]}`} className="shrink-0 rounded-lg px-2 py-1.5 text-sm font-bold text-brand-accent hover:bg-slate-50 hover:text-brand-ink">{screen.label}</Link>}
                      <Switch checked={section.on} disabled={!canEdit || busy !== ''} label={`Mostrar ${names[section.key]}`} onChange={(on) => saveSections(site.sections.map((row) => (row.key === section.key ? { ...row, on } : row)), `switch-${section.key}`)} />
                    </div>
                    {section.key === 'photos' && data.preview.photos.length > 0 && (
                      <ul className="flex flex-wrap gap-2 pl-1">
                        {data.preview.photos.map((photo, i) => (
                          <li key={photo.id}><button type="button" disabled={!canPhotos} onClick={() => setEditing(`photo:${photo.id}`)} aria-label={`Editar la descripción de la foto ${i + 1}${photo.caption ? `: ${photo.caption}` : ''}`} title={photo.caption ?? 'Sin descripción'} className="block h-14 w-16 overflow-hidden rounded-lg border border-slate-200 enabled:cursor-pointer enabled:hover:border-brand-accent"><img src={photo.small} alt="" loading="lazy" className="h-full w-full object-cover" /></button></li>
                        ))}
                      </ul>
                    )}
                  </li>
                );
              })}
            </ul>
            <p className="text-xs text-slate-500">La reserva, el horario y la ubicación siempre se muestran. El horario y la dirección salen de <Link href="/branches" className="font-bold text-brand-accent hover:text-brand-ink">Sedes</Link>.</p>
          </section>

          <section className={cardClass} data-site-app>
            <div className="flex items-start justify-between gap-3">
              <SectionTitle>Tu app</SectionTitle>
              <Switch checked={data.app.on} disabled={!canEdit || !data.app.available || busy !== ''} label="Ofrecer tu app" onChange={(on) => run('app', () => api.put('/microsite/app', { on }), 'No se pudo cambiar tu app.')} />
            </div>
            {!data.app.available && <p className="text-sm text-amber-800">Tu plan no incluye la app de tu negocio.</p>}
            <div className="flex items-center gap-4">
              {data.app.identity.icon ? <img src={data.app.identity.icon} alt="Ícono de tu app" className="h-16 w-16 shrink-0 rounded-2xl object-cover" /> : <span aria-label="Ícono de tu app" role="img" className="grid h-16 w-16 shrink-0 place-items-center rounded-2xl bg-brand text-lg font-black text-white">{data.app.identity.initials}</span>}
              <p className="text-sm text-slate-600">Tus {vocab.clients.toLowerCase()} la instalan desde tu página, con el nombre «{data.app.identity.short_name}» y este ícono. No necesitan una tienda de apps.</p>
            </div>
            {canEdit && data.app.available && (
              <>
                <ImagePick name="app-icon" label="Cambiar ícono" busy={busy === 'icon'} disabled={busy !== ''} onPick={(file) => { const body = new FormData(); body.append('icon', file); run('icon', () => api.post('/microsite/app/icon', body, { headers: { 'Content-Type': 'multipart/form-data' } }), 'No se pudo subir el ícono.'); }} onReset={data.app.identity.own_icon ? () => run('icon', () => api.delete('/microsite/app/icon'), 'No se pudo quitar el ícono.') : undefined} />
                <p className="text-xs text-slate-500">{IMAGE_HINT} Mejor cuadrada. El original sale de tu logo o de tus iniciales.</p>
              </>
            )}
          </section>
        </div>

        <aside className={`xl:sticky xl:top-4 ${tab === 'edit' ? 'hidden xl:block' : ''}`} aria-label="Vista previa de tu página">
          <p className="mb-2 hidden text-xs font-bold text-slate-600 xl:block">Vista previa</p>
          <div tabIndex={0} role="region" aria-label="Vista previa, desplázate para verla completa" className="h-[calc(100vh-11rem)] min-h-96 overflow-y-auto rounded-3xl border-4 border-slate-300 bg-white" data-site-preview>
            {page(visibleSections(site.sections, content))}
          </div>
        </aside>
      </div>

      <FormDrawer isOpen={editing !== null} onClose={close} title={TITLES[editing?.split(':')[0] ?? 'cover']} icon={<Pencil size={18} />}>
        {editing === 'cover' && <CoverForm {...form} />}
        {editing === 'offer' && <OfferForm {...form} />}
        {editing === 'about' && <AboutForm {...form} />}
        {editing === 'faq' && <FaqForm {...form} />}
        {editing?.startsWith('photo:') && <PhotoForm key={editing} {...form} id={editing.slice(6)} />}
        {editing && (
          <div className="mt-6 space-y-2">
            <p className="text-xs font-bold text-slate-600">Así se verá</p>
            <div key={editing} ref={(box) => { const target = part && box?.querySelector<HTMLElement>(`[data-site-section="${part}"]`); if (box && target) box.scrollTop += target.getBoundingClientRect().top - box.getBoundingClientRect().top; }} tabIndex={0} role="region" aria-label="Así se verá, desplázate para verlo completo" className="h-96 overflow-y-auto rounded-2xl border-4 border-slate-300 bg-white" data-site-sample>{page(part ? [part] : [])}</div>
          </div>
        )}
      </FormDrawer>
    </div>
  );
}
