import type { Metadata } from 'next';
import type { SitioSchemas } from '@/types/panel';
import { webFresh, webGet } from '@/features/web/api';
import { ensureModuleCatalog, type ModuleRow } from '@/lib/modules';
import { getSite } from '@/features/web/site';
import SiteShell from '@/features/web/components/SiteShell';
import HomeView from '@/features/web/components/home/HomeView';
import PostView from '@/features/web/components/blog/PostView';

export const dynamic = 'force-dynamic';

export const metadata: Metadata = { title: 'Vista previa', robots: { index: false, follow: false } };

export default async function PreviewPage({ params }: { params: Promise<{ token: string }> }) {
  await ensureModuleCatalog(() => webGet<ModuleRow[]>('/modules'));
  const { token } = await params;
  const preview = await webFresh<SitioSchemas['SitePreviewData']>(`/web/preview/${encodeURIComponent(token)}`).catch(() => null);

  if (!preview) {
    return (
      <main className="min-h-screen grid place-items-center bg-white p-6 text-center text-ink" data-preview-expired>
        <div className="space-y-2"><h1 className="text-2xl font-semibold text-brand-ink">Esta vista previa ya venció</h1><p className="text-ink-soft">Vuelve a la consola y ábrela otra vez.</p></div>
      </main>
    );
  }

  const site = preview.kind === 'home' ? preview.data : await getSite();

  return (
    <SiteShell preview={site}>
      <p role="status" className="bg-visit-pending px-4 py-2 text-center text-sm font-semibold text-visit-pending-ink" data-preview-note>Vista previa: todavía no se publica</p>
      {preview.kind === 'home' ? <HomeView data={preview.data} /> : <PostView data={preview.data} site={site.site} images={site.images} />}
    </SiteShell>
  );
}
