import Link from 'next/link';
import { shortDate } from '@/features/web/web';
import { sanitizeHtml } from '@/lib/richText';
import type { SitioSchemas } from '@/types/panel';

export type LegalPayload = SitioSchemas['LegalPage'];

export const LEGAL_PAGES: Record<string, string> = {
  terminos: 'Términos y condiciones',
  privacidad: 'Política de privacidad',
  cookies: 'Política de cookies',
};

export const LISTING_LEGAL_PAGES: Record<string, string> = {
  reserva: 'Términos para quien reserva',
  privacidad: LEGAL_PAGES.privacidad,
  cookies: LEGAL_PAGES.cookies,
};

export default function LegalArticle({ page, data, pages = LEGAL_PAGES, basePath = '/legal', complaintsHref = '/reclamaciones' }: { page: string; data: LegalPayload; pages?: Record<string, string>; basePath?: string; complaintsHref?: string | null }) {
  return (
    <article className="max-w-3xl mx-auto px-4 sm:px-6 py-10 sm:py-14 space-y-6" data-legal={page}>
      <nav className="flex flex-wrap gap-2 text-sm" aria-label="Páginas legales">
        {Object.entries(pages).map(([key, label]) => (
          <Link key={key} href={`${basePath}/${key}`} className={`px-3 py-1.5 rounded-full border font-semibold ${key === page ? 'bg-brand text-white border-transparent' : 'bg-white border-slate-200 text-slate-600 hover:text-brand-ink'}`}>{label}</Link>
        ))}
        {complaintsHref && <Link href={complaintsHref} className="px-3 py-1.5 rounded-full border bg-white border-slate-200 text-slate-600 hover:text-brand-ink font-semibold">Libro de Reclamaciones</Link>}
      </nav>
      <h1 className="text-3xl sm:text-4xl font-black text-brand-ink tracking-tight">{data.title}</h1>
      {data.updated_at && <p className="text-xs text-slate-500">Actualizado el {shortDate(data.updated_at)}</p>}
      <div className="rich-text text-slate-700 bg-white border border-slate-200 rounded-2xl p-5 sm:p-8" dangerouslySetInnerHTML={{ __html: sanitizeHtml(data.html ?? '') }} />
    </article>
  );
}
