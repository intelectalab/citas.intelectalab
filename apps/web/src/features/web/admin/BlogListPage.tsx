'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { ExternalLink, Lightbulb, Newspaper, Trash2 } from 'lucide-react';
import type { SitioSchemas } from '@/types/panel';
import { api } from '@/lib/axios';
import Badge from '@/app/components/common/Badge';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { DataTable, type Column } from '@/app/components/ui/table/DataTable';
import { apiError } from '@/features/appointments/appointments';
import { shortDate } from '../web';
import BlogIdeas from './BlogIdeas';
import SiteTabs from './SiteTabs';
import { plainButton } from './siteForm';

type Post = SitioSchemas['AdminPost'];
type State = NonNullable<Post['state']>;

const STATES: Record<State, { label: string; tone: string }> = {
  published: { label: 'Publicado', tone: 'bg-emerald-50 text-emerald-700' },
  scheduled: { label: 'Programado', tone: 'bg-sky-50 text-sky-800' },
  draft: { label: 'Borrador', tone: 'bg-slate-100 text-slate-700' },
};

const TABS = [{ id: 'all', label: 'Todos' }, { id: 'published', label: 'Publicados' }, { id: 'scheduled', label: 'Programados' }, { id: 'draft', label: 'Borradores' }];
const stateOf = (post: Post): State => post.state ?? post.status;
const brought = (post: Post) => (post.leads ?? 0) + (post.signups ?? 0);

export default function BlogListPage() {
  const router = useRouter();
  const [items, setItems] = useState<Post[]>([]);
  const [tab, setTab] = useState('all');
  const [search, setSearch] = useState('');
  const [ideas, setIdeas] = useState(false);
  const [removing, setRemoving] = useState<Post | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = useCallback(() => {
    api.get<SitioSchemas['AdminPostsList']>('/admin/web/posts').then((res) => setItems(res.data.items)).catch((err) => setError(apiError(err, 'No se pudo cargar el blog.')));
  }, []);
  useEffect(() => { load(); }, [load]);

  const remove = async () => {
    if (!removing) return;
    try {
      setBusy(true);
      await api.delete(`/admin/web/posts/${removing.id}`);
      setNotice('Artículo eliminado.');
      load();
    } catch (err) {
      setError(apiError(err, 'No se pudo eliminar el artículo.'));
    } finally {
      setBusy(false);
      setRemoving(null);
    }
  };

  const term = search.trim().toLowerCase();
  const shown = items.filter((post) => (tab === 'all' || stateOf(post) === tab) && (!term || post.title.toLowerCase().includes(term)));
  const best = items.reduce<Post | null>((top, post) => (brought(post) > (top ? brought(top) : 0) ? post : top), null);
  const tiles: [string, string][] = [
    ['Visitas a artículos', items.reduce((sum, post) => sum + (post.views ?? 0), 0).toLocaleString('es-PE')],
    ['Interesados que trajo', items.reduce((sum, post) => sum + brought(post), 0).toLocaleString('es-PE')],
    ['El que más trajo', best?.title ?? 'Todavía ninguno'],
  ];

  const columns: Column<Post>[] = [
    { header: 'Artículo', cell: (post) => <Link href={`/admin/blog/${post.id}`} className="flex min-w-56 items-center gap-3">{post.cover_url ? <img src={post.cover_url} alt="" className="h-12 w-16 shrink-0 rounded-lg object-cover" /> : <span className="grid h-12 w-16 shrink-0 place-items-center rounded-lg bg-slate-100 text-slate-500"><Newspaper size={18} aria-hidden="true" /></span>}<span className="min-w-0"><span className="block font-semibold text-brand-ink hover:underline">{post.title}</span><span className="block text-[13px] text-slate-600">{post.business_type_name ?? 'Todos los rubros'}</span></span></Link> },
    { header: 'Estado', cell: (post) => <span className="space-y-1"><Badge tone={STATES[stateOf(post)].tone} bold>{STATES[stateOf(post)].label}</Badge>{post.published_at && stateOf(post) !== 'draft' && <span className="block text-[13px] text-slate-600">{shortDate(post.published_at)}</span>}{post.revision && <span className="block text-[13px] text-amber-800">Con cambios sin publicar</span>}</span> },
    { header: 'Visitas', cell: (post) => <span className="tabular-nums" data-post-stats>{post.views ?? 0}</span> },
    { header: 'Interesados', cell: (post) => <span className="tabular-nums">{brought(post)}</span> },
    { header: 'Google', cell: (post) => post.seo_warnings.length ? <span className="text-[13px] text-amber-800" title={post.seo_warnings.join('\n')} data-seo-warnings={post.seo_warnings.length}>{post.seo_warnings.length === 1 ? '1 mejora' : `${post.seo_warnings.length} mejoras`}</span> : <span className="text-[13px] text-emerald-700">Listo</span> },
    { header: 'Acciones', cell: (post) => <span className="flex gap-1">{stateOf(post) === 'published' && <a href={`/blog/${post.slug}`} target="_blank" rel="noopener noreferrer" aria-label={`Ver «${post.title}» en el sitio`} className="grid h-10 w-10 place-items-center rounded-lg text-slate-600 hover:bg-slate-100"><ExternalLink size={16} /></a>}<button type="button" aria-label={`Eliminar «${post.title}»`} onClick={() => setRemoving(post)} className="grid h-10 w-10 place-items-center rounded-lg text-slate-600 hover:bg-rose-50 hover:text-rose-700 cursor-pointer"><Trash2 size={16} /></button></span> },
  ];

  return (
    <div className="space-y-5 pb-10 font-sans" data-blog-admin>
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div><h1 className="flex items-center gap-2.5 text-2xl font-black text-brand-ink tracking-tight"><Newspaper className="w-6 h-6 text-brand-accent" /> Blog</h1><p className="text-sm text-slate-600">Artículos del sitio para que más negocios te encuentren en Google.</p></div>
        <button type="button" onClick={() => setIdeas(true)} className={plainButton}><Lightbulb size={16} /> Ideas de temas</button>
      </div>
      <SiteTabs current="blog" />
      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />
      <dl className="grid grid-cols-1 sm:grid-cols-3 rounded-2xl border border-slate-200 bg-white divide-y sm:divide-y-0 sm:divide-x divide-slate-200" data-blog-summary>{tiles.map(([label, value]) => <div key={label} className="min-w-0 px-5 py-4"><dt className="text-[13px] text-slate-600">{label}</dt><dd className="mt-1 truncate text-lg font-semibold text-brand-ink" title={value}>{value}</dd></div>)}</dl>
      <DataTable<Post>
        title="Artículos"
        primaryActionLabel="Nuevo artículo"
        onPrimaryAction={() => router.push('/admin/blog/nuevo')}
        tabs={TABS.map((item) => ({ ...item, count: item.id === 'all' ? items.length : items.filter((post) => stateOf(post) === item.id).length }))}
        activeTab={tab}
        onTabChange={setTab}
        searchTerm={search}
        onSearchChange={setSearch}
        columns={columns}
        data={shown}
        getItemKey={(post) => post.id}
        entityLabel={shown.length === 1 ? 'artículo' : 'artículos'}
        sortOptions={[{ id: 'updated', label: 'Última edición', type: 'date', value: (post) => post.updated_at }, { id: 'published', label: 'Publicación', type: 'date', value: (post) => post.published_at }]}
      />
      {ideas && <BlogIdeas onClose={() => setIdeas(false)} />}
      <AppModal isOpen={Boolean(removing)} type="confirm" variant="danger" title="¿Eliminar el artículo?" message={`«${removing?.title ?? ''}» se borra y no se puede recuperar. Si estaba publicado, su dirección dará «no encontrado».`} confirmText="Eliminar" cancelText="Cancelar" onConfirm={remove} onClose={() => setRemoving(null)} isLoading={busy} />
    </div>
  );
}
