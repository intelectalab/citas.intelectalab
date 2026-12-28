'use client';

import { useCallback, useEffect, useState } from 'react';
import { ArrowDown, ArrowUp, ExternalLink, Globe, Loader2, Monitor, Pencil, Smartphone } from 'lucide-react';
import type { SitioSchemas } from '@/types/panel';
import { api } from '@/lib/axios';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { apiError } from '@/features/appointments/appointments';
import DemoDrawer from './DemoDrawer';
import DemoBusinessesDrawer from './DemoBusinessesDrawer';
import HomeDrawer, { type HomeValues } from './HomeDrawer';
import SiteTabs from './SiteTabs';
import { plainButton, primaryButton } from './siteForm';

type Data = SitioSchemas['SiteHomeData'];
type Ask = { kind: 'publish' } | { kind: 'discard' } | { kind: 'restore'; id: string; at: string };

const when = (iso: string) => new Date(iso.includes('T') ? iso : `${iso.replace(' ', 'T')}Z`).toLocaleString('es-PE', { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit', timeZone: 'America/Lima' });

const ASK = {
  publish: { title: '¿Publicar la página de inicio?', message: 'Todos los que entren al sitio verán estos cambios. La versión que está ahora queda guardada.', confirm: 'Publicar' },
  discard: { title: '¿Descartar los cambios?', message: 'Se borra el borrador y vuelves a lo que está publicado.', confirm: 'Descartar' },
  restore: { title: '¿Volver a esta versión?', message: 'Reemplaza de inmediato lo publicado: textos, orden, secciones y promoción. Lo que está ahora también queda guardado como versión.', confirm: 'Volver a esta' },
};

export default function SiteHomePage() {
  const [data, setData] = useState<Data | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  const [part, setPart] = useState<string | null>(null);
  const [demo, setDemo] = useState(false);
  const [examples, setExamples] = useState(false);
  const [ask, setAsk] = useState<Ask | null>(null);
  const [phone, setPhone] = useState(false);
  const [round, setRound] = useState(0);

  const take = useCallback((next: Data) => {
    setData(next);
    setRound((value) => value + 1);
  }, []);

  useEffect(() => {
    api.get<Data>('/admin/site/home').then((res) => take(res.data)).catch((err) => setError(apiError(err, 'No se pudo cargar la página de inicio.')));
  }, [take]);

  const save = async (values: HomeValues): Promise<string | null> => {
    try {
      setBusy(true);
      setNotice('');
      take((await api.put<Data>('/admin/site/home', values)).data);
      setError('');
      return null;
    } catch (err) {
      return apiError(err, 'No se pudo guardar el borrador.');
    } finally {
      setBusy(false);
    }
  };

  const change = async (sections: HomeValues['sections']) => {
    if (!data) return;
    const message = await save({ ...data.values, sections });
    if (message) setError(message);
  };

  const confirm = async () => {
    if (!ask) return;
    try {
      setBusy(true);
      const res = ask.kind === 'publish' ? await api.post<Data>('/admin/site/home/publish') : ask.kind === 'discard' ? await api.delete<Data>('/admin/site/home') : await api.post<Data>(`/admin/site/home/versions/${ask.id}/restore`);
      take(res.data);
      setError('');
      setNotice(ask.kind === 'discard' ? 'Cambios descartados.' : 'Listo: el sitio muestra los cambios en menos de un minuto.');
    } catch (err) {
      setError(apiError(err, 'No se pudo completar.'));
    } finally {
      setBusy(false);
      setAsk(null);
    }
  };

  if (!data) return <div className="space-y-3"><ErrorAlert message={error} />{!error && <Loader2 className="animate-spin text-slate-500" />}</div>;

  const rows = data.values.sections;
  const info = new Map(data.sections.map((section) => [section.id, section]));
  const original = data.sections.map((section) => section.id).join() === rows.map((row) => row.id).join();
  const move = (index: number, step: number) => {
    const next = [...rows];
    [next[index], next[index + step]] = [next[index + step], next[index]];
    void change(next);
  };
  const icon = 'grid h-10 w-10 shrink-0 place-items-center rounded-lg text-slate-600 hover:bg-slate-100 hover:text-brand-ink disabled:opacity-30 cursor-pointer disabled:cursor-default';
  const preview = `/vista-previa/${data.token}`;

  return (
    <div className="space-y-5 pb-10 font-sans" data-site-home>
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="flex items-center gap-2.5 text-2xl font-black text-brand-ink tracking-tight"><Globe className="w-6 h-6 text-brand-accent" /> Sitio web</h1>
          <p className="text-sm text-slate-600">{data.has_draft ? `Borrador guardado${data.draft_at ? ` el ${when(data.draft_at)}` : ''} · Todavía no se ve en el sitio` : 'El sitio muestra lo que ves aquí.'}</p>
        </div>
        <div className="flex flex-wrap gap-2">
          {data.has_draft && <button type="button" disabled={busy} onClick={() => setAsk({ kind: 'discard' })} className={plainButton}>Descartar</button>}
          <button type="button" disabled={busy || !data.has_draft} onClick={() => setAsk({ kind: 'publish' })} className={primaryButton} data-home-publish>Publicar</button>
        </div>
      </div>
      <SiteTabs current="home" />
      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />

      <div className="grid grid-cols-1 xl:grid-cols-[minmax(0,26rem)_minmax(0,1fr)] gap-6 items-start">
        <div className="space-y-5 min-w-0">
          <section className="rounded-2xl border border-slate-200 bg-white divide-y divide-slate-100">
            {[['landing', 'Portada', data.values.landing.title], ['promo', 'Barra de promoción', data.values.promo_enabled ? data.values.promo_text : 'Apagada']].map(([id, label, text]) => <div key={id} className="flex items-center gap-3 px-4 py-3"><span className="min-w-0 flex-1"><b className="block text-sm font-semibold text-brand-ink">{label}</b><span className="block truncate text-[13px] text-slate-600">{text}</span></span><button type="button" onClick={() => setPart(id!)} className={plainButton} aria-label={`Editar ${label}`}>Editar</button></div>)}
            <div className="flex items-center gap-3 px-4 py-3"><span className="min-w-0 flex-1"><b className="block text-sm font-semibold text-brand-ink">Página de demostración</b><a href="/demostracion" target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 text-[13px] text-slate-600 underline underline-offset-2">/demostracion <ExternalLink size={12} aria-hidden="true" /></a></span><button type="button" onClick={() => setDemo(true)} className={plainButton} aria-label="Editar Página de demostración">Editar</button></div>
            <div className="flex items-center gap-3 px-4 py-3"><span className="min-w-0 flex-1"><b className="block text-sm font-semibold text-brand-ink">Negocios de ejemplo</b><span className="block text-[13px] text-slate-600">Página y panel para probar en /demostracion</span></span><button type="button" onClick={() => setExamples(true)} className={plainButton} aria-label="Editar Negocios de ejemplo">Editar</button></div>
          </section>
          <section className="rounded-2xl border border-slate-200 bg-white" data-home-sections>
            <div className="flex flex-wrap items-center justify-between gap-2 px-4 pt-4 pb-2"><h2 className="font-semibold text-brand-ink">Secciones</h2><span className="text-[13px] text-slate-600">{rows.filter((row) => row.on).length} de {rows.length} visibles</span></div>
            <ol className="divide-y divide-slate-100">
              {rows.map((row, index) => {
                const section = info.get(row.id);
                if (!section) return null;
                const editable = section.texts || row.id === 'rubros' || row.id === 'planes';
                return (
                  <li key={row.id} className="flex items-center gap-1 px-3 py-2.5" data-home-section={row.id}>
                    <span className="min-w-0 flex-1 pl-1"><b className={`block text-sm font-semibold ${row.on ? 'text-brand-ink' : 'text-slate-500'}`}>{section.label}</b><span className="block text-[13px] text-slate-600">{section.filled ? section.hint : 'Sin contenido: no se muestra hasta que lo llenes'}</span></span>
                    {editable && <button type="button" aria-label={`Editar ${section.label}`} onClick={() => setPart(row.id)} className={icon}><Pencil size={15} /></button>}
                    <button type="button" aria-label={`Subir ${section.label}`} disabled={busy || index === 0} onClick={() => move(index, -1)} className={icon}><ArrowUp size={16} /></button>
                    <button type="button" aria-label={`Bajar ${section.label}`} disabled={busy || index === rows.length - 1} onClick={() => move(index, 1)} className={icon}><ArrowDown size={16} /></button>
                    <Switch label={`Mostrar ${section.label}`} checked={row.on} disabled={busy} onChange={(on) => void change(rows.map((item) => (item.id === row.id ? { ...item, on } : item)))} />
                  </li>
                );
              })}
            </ol>
            {!original && <button type="button" disabled={busy} onClick={() => void change(data.sections.map((section) => rows.find((row) => row.id === section.id) ?? { id: section.id, on: true }))} className="m-3 min-h-10 px-2 text-sm font-semibold text-brand-ink underline underline-offset-4 cursor-pointer">Volver al orden original</button>}
          </section>
          {data.versions.length > 0 && (
            <section className="rounded-2xl border border-slate-200 bg-white" data-home-versions>
              <h2 className="px-4 pt-4 pb-2 font-semibold text-brand-ink">Versiones</h2>
              <ul className="divide-y divide-slate-100">{data.versions.map((version) => <li key={version.id} className="flex items-center gap-3 px-4 py-3"><span className="min-w-0 flex-1 text-sm"><b className="block font-semibold text-brand-ink">{when(version.at)}</b><span className="block text-[13px] text-slate-600">{[version.note, version.by].filter(Boolean).join(' · ')}</span></span>{version.current ? <span className="text-[13px] font-semibold text-emerald-700">En el sitio</span> : <button type="button" disabled={busy} onClick={() => setAsk({ kind: 'restore', id: version.id, at: when(version.at) })} className={plainButton}>Volver a esta</button>}</li>)}</ul>
            </section>
          )}
        </div>
        <section className="min-w-0 space-y-3 xl:sticky xl:top-4">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="font-semibold text-brand-ink">Vista previa</h2>
            <div className="flex gap-2"><button type="button" aria-pressed={!phone} onClick={() => setPhone(false)} className={`${plainButton} ${!phone ? 'border-brand bg-brand-tint text-brand-ink' : ''}`}><Monitor size={15} /> Computadora</button><button type="button" aria-pressed={phone} onClick={() => setPhone(true)} className={`${plainButton} ${phone ? 'border-brand bg-brand-tint text-brand-ink' : ''}`}><Smartphone size={15} /> Celular</button><a href={preview} target="_blank" rel="noopener noreferrer" aria-label="Abrir la vista previa en otra pestaña" className={plainButton}><ExternalLink size={15} /></a></div>
          </div>
          <div className="overflow-hidden rounded-2xl border border-slate-300 bg-slate-100"><iframe key={round} src={preview} title="Vista previa de la página de inicio" className={`block h-[75vh] bg-white ${phone ? 'mx-auto w-[390px] max-w-full' : 'w-full'}`} /></div>
        </section>
      </div>

      {part && <HomeDrawer key={part} part={part} data={data} onSave={save} onClose={() => setPart(null)} />}
      {examples && <DemoBusinessesDrawer onClose={() => setExamples(false)} onSaved={setNotice} />}
      {demo && <DemoDrawer onClose={() => setDemo(false)} onSaved={setNotice} />}
      <AppModal isOpen={Boolean(ask)} title={ask ? ASK[ask.kind].title : ''} message={ask ? `${ask.kind === 'restore' ? `Versión del ${ask.at}. ` : ''}${ASK[ask.kind].message}` : ''} confirmText={ask ? ASK[ask.kind].confirm : ''} cancelText="Cancelar" variant={ask?.kind === 'discard' ? 'danger' : 'default'} onConfirm={confirm} onClose={() => setAsk(null)} isLoading={busy} />
    </div>
  );
}
