import type { Metadata } from 'next';
import { notFound } from 'next/navigation';
import LegalArticle, { LEGAL_PAGES, LISTING_LEGAL_PAGES, type LegalPayload } from '@/features/web/components/LegalArticle';
import { webFind } from '@/features/web/api';
import { getSite } from '@/features/web/site';

export const revalidate = 60;

const PAGES: Record<string, string> = { ...LEGAL_PAGES, reserva: LISTING_LEGAL_PAGES.reserva };

export async function generateMetadata({ params }: { params: Promise<{ page: string }> }): Promise<Metadata> {
  const { page } = await params;
  const { site } = await getSite();
  if (!PAGES[page]) return { title: 'Página no encontrada', robots: { index: false } };

  return { title: PAGES[page], description: `${PAGES[page]} de ${site.product_name}.`, alternates: { canonical: `/legal/${page}` } };
}

export default async function LegalPage({ params }: { params: Promise<{ page: string }> }) {
  const { page } = await params;
  if (!PAGES[page]) notFound();
  const data = await webFind<LegalPayload>(`/web/legal/${page}`);
  if (!data) notFound();

  return <LegalArticle page={page} data={data} pages={page === 'reserva' ? PAGES : LEGAL_PAGES} />;
}
