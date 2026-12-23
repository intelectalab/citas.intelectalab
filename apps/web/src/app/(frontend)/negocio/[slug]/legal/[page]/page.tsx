import type { Metadata } from 'next';
import Link from 'next/link';
import { notFound, permanentRedirect } from 'next/navigation';
import { ArrowLeft } from 'lucide-react';
import ListingShell from '@/features/marketplace/public/ListingShell';
import { listingIdentity, marketListing } from '@/features/marketplace/public/load';
import { bookingSlug } from '@/features/marketplace/public/market';
import LegalArticle, { LISTING_LEGAL_PAGES, type LegalPayload } from '@/features/web/components/LegalArticle';
import { getSite } from '@/features/web/site';
import { webGet } from '@/features/web/web';

export const revalidate = 60;

type Params = { params: Promise<{ slug: string; page: string }> };

export async function generateMetadata({ params }: Params): Promise<Metadata> {
  const { slug, page } = await params;
  if (!LISTING_LEGAL_PAGES[page]) return { title: 'Página no encontrada', robots: { index: false } };
  if (page === 'privacidad') return { title: { absolute: LISTING_LEGAL_PAGES[page] }, alternates: { canonical: `/negocio/${slug}/legal/privacidad` } };

  return { title: { absolute: LISTING_LEGAL_PAGES[page] }, alternates: { canonical: `/legal/${page}` } };
}

export default async function ListingLegalPage({ params }: Params) {
  const { slug, page } = await params;
  if (!LISTING_LEGAL_PAGES[page]) notFound();
  const [listing, legal, { site }] = await Promise.all([marketListing(slug), webGet<LegalPayload>(`/web/legal/${page}`), getSite()]);
  if (!listing || !legal) notFound();
  if ('redirect' in listing) permanentRedirect(`/negocio/${listing.redirect}/legal/${page}`);

  const card = listing.listing;
  const identity = await listingIdentity(bookingSlug(card.booking_path));
  const own = page === 'privacidad' && identity?.privacy?.html ? identity.privacy : null;
  const data = own ? { ...legal, html: (own.html ?? '').replace(/^\s*<h2>\s*Política de privacidad\s*<\/h2>/i, ''), updated_at: own.updated_at } : legal;

  return (
    <ListingShell site={site} slug={card.slug} name={card.name} identity={identity} bookingPath={card.booking_path}>
      <div className="max-w-3xl mx-auto px-4 sm:px-6 pt-6 -mb-6">
        <Link href={`/negocio/${card.slug}`} className="inline-flex items-center gap-1.5 text-sm font-bold text-brand-accent hover:text-brand-ink" data-listing-back><ArrowLeft size={16} /> Volver a {card.name}</Link>
      </div>
      <LegalArticle page={page} data={data} pages={LISTING_LEGAL_PAGES} basePath={`/negocio/${card.slug}/legal`} complaintsHref={identity?.code ? `/reclamaciones/${identity.code}` : null} />
    </ListingShell>
  );
}
