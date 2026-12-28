import type { Metadata, Viewport } from 'next';
import { notFound } from 'next/navigation';
import PublicBookingPage, { type PublicInfo } from '@/features/booking/components/PublicBookingPage';
import { WEEK_ORDER, dayHours, schemaType } from '@/features/marketplace/public/market';
import { appMetadata, businessSite } from '@/features/microsite/load';
import type { PublicSite } from '@/features/microsite/types';
import { orNull, siteOfSlug, webLive } from '@/features/web/api';
import { clip, jsonLd } from '@/features/web/web';

type Params = { params: Promise<{ slug: string }> };

const bookingInfo = (slug: string) => webLive(`/public/booking/${slug}`).then((data) => data as PublicInfo | null).catch(orNull);

const isDemo = (slug: string) => slug.startsWith('ejemplo--');

const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

export async function generateViewport({ params }: Params): Promise<Viewport> {
  const site = await businessSite((await params).slug).catch(orNull);
  return site?.app ? { themeColor: site.app.color } : {};
}

export async function generateMetadata({ params }: Params): Promise<Metadata> {
  const { slug } = await params;
  if (isDemo(slug)) return { title: 'Negocio de ejemplo', robots: { index: false, follow: false } };
  const [host, site] = await Promise.all([siteOfSlug(slug), businessSite(slug).catch(orNull)]);
  if (!host) return { title: 'Reservar cita' };
  const info = site?.active ? await bookingInfo(slug) : null;
  const title = `${info?.page.title ?? host.name} · Reservar cita`;
  const url = site?.canonical_url ?? host.canonical_url;
  const text = info ? clip(info.page.description ?? site?.about ?? `Reserva tu cita en ${info.page.title} en línea.`) : undefined;

  return {
    title: { absolute: title },
    description: text,
    alternates: { canonical: url },
    openGraph: { title, description: text, url, type: 'website', siteName: info?.page.title ?? host.name, images: info?.page.cover_url ? [{ url: info.page.cover_url }] : undefined },
    ...appMetadata(site?.app),
  };
}

function schemaOf(info: PublicInfo, site: PublicSite) {
  const branch = info.branches?.[0];
  const reviews = site.reviews;
  return {
    '@context': 'https://schema.org',
    '@type': schemaType({ business_type_slug: site.schema_type, business_group_slug: null }),
    '@id': `${site.canonical_url}#negocio`,
    name: info.page.title,
    url: site.canonical_url,
    description: info.page.description ?? site.about ?? undefined,
    image: [info.page.cover_url, ...(site.photos ?? []).slice(0, 4).map((photo) => photo.url)].filter(Boolean),
    logo: info.brand.logo ?? undefined,
    telephone: branch?.phone ?? info.contact?.phone ?? undefined,
    address: branch?.address ? { '@type': 'PostalAddress', streetAddress: branch.address, addressCountry: 'PE' } : undefined,
    openingHoursSpecification: branch ? WEEK_ORDER.flatMap((day) => dayHours(branch.hours, day).map((slot) => ({ '@type': 'OpeningHoursSpecification', dayOfWeek: `https://schema.org/${DAYS[day]}`, opens: slot.opens, closes: slot.closes }))) : undefined,
    aggregateRating: reviews && reviews.average !== null && reviews.comments > 0 ? { '@type': 'AggregateRating', ratingValue: reviews.average, reviewCount: reviews.comments, bestRating: 5, worstRating: 1 } : undefined,
    review: reviews?.items.slice(0, 5).map((item) => ({ '@type': 'Review', author: { '@type': 'Person', name: item.author }, datePublished: item.date, reviewBody: item.comment, reviewRating: { '@type': 'Rating', ratingValue: item.stars, bestRating: 5, worstRating: 1 } })),
    potentialAction: info.open ? { '@type': 'ReserveAction', target: `${site.canonical_url}?reservar=1` } : undefined,
  };
}

export default async function Page({ params }: Params) {
  const { slug } = await params;
  let site: PublicSite | null | undefined;
  try {
    site = await businessSite(slug);
  } catch (error) {
    orNull(error);
  }
  if (site === null) notFound();
  const info = site?.active ? await bookingInfo(slug) : null;

  return (
    <>
      {info && site && !info.demo && <script type="application/ld+json" dangerouslySetInnerHTML={jsonLd(schemaOf(info, site))} />}
      <PublicBookingPage slug={slug} site={site ?? null} initial={info} />
    </>
  );
}
