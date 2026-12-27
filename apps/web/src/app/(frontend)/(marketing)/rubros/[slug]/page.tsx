import type { Metadata } from 'next';
import { notFound } from 'next/navigation';
import RubroView from '@/features/web/components/rubro/RubroView';
import { webFind, webGet } from '@/features/web/api';
import { jsonLd, offers, siteUrl } from '@/features/web/web';
import { shareImages } from '@/lib/brand';
import { getSite } from '@/features/web/site';
import { ensureModuleCatalog, type ModuleRow } from '@/lib/modules';

import type { SitioSchemas } from '@/types/panel';
export const revalidate = 60;

type Payload = SitioSchemas['BusinessTypePage'];

async function load(slug: string): Promise<Payload | null> {
  return webFind<Payload>(`/web/rubros/${encodeURIComponent(slug)}`);
}

export async function generateMetadata({ params }: { params: Promise<{ slug: string }> }): Promise<Metadata> {
  const { slug } = await params;
  const [data, { site }] = await Promise.all([load(slug), getSite()]);
  if (!data) return { title: 'Rubro no encontrado', robots: { index: false } };
  const type = data.business_type;
  const seo = type.seo;
  const title = seo?.title ?? type.name;
  const description = seo?.description ?? undefined;
  const images = seo?.image_url ? [{ url: seo.image_url, alt: type.name }] : shareImages(site.product_name);

  return {
    title,
    description,
    alternates: { canonical: seo?.canonical ?? `/rubros/${type.slug}` },
    robots: seo?.noindex ? { index: false, follow: true } : undefined,
    openGraph: { title, description, url: `/rubros/${type.slug}`, images },
  };
}

export default async function BusinessTypePage({ params }: { params: Promise<{ slug: string }> }) {
  await ensureModuleCatalog(() => webGet<ModuleRow[]>('/modules'));
  const { slug } = await params;
  const [data, { site, plans, images, business_types: all }] = await Promise.all([load(slug), getSite()]);
  if (!data) notFound();

  const type = data.business_type;
  const url = await siteUrl(site);
  const content = type.content ?? null;

  const schema = [
    {
      '@context': 'https://schema.org',
      '@type': 'SoftwareApplication',
      name: `${site.product_name} para ${type.short_name}`,
      applicationCategory: 'BusinessApplication',
      operatingSystem: 'Web',
      description: type.description,
      url: `${url}/rubros/${type.slug}`,
      offers: offers(plans, url),
    },
    ...(content?.faq.length ? [{ '@context': 'https://schema.org', '@type': 'FAQPage', mainEntity: content.faq.map((item) => ({ '@type': 'Question', name: item.q, acceptedAnswer: { '@type': 'Answer', text: item.a } })) }] : []),
    {
      '@context': 'https://schema.org',
      '@type': 'BreadcrumbList',
      itemListElement: [
        { '@type': 'ListItem', position: 1, name: 'Inicio', item: url },
        { '@type': 'ListItem', position: 2, name: 'Rubros', item: `${url}/rubros` },
        { '@type': 'ListItem', position: 3, name: type.name, item: `${url}/rubros/${type.slug}` },
      ],
    },
  ];

  return (
    <>
      <script type="application/ld+json" dangerouslySetInnerHTML={jsonLd(schema)} />

      <RubroView data={data} site={site} plans={plans} images={images} all={all} />
    </>
  );
}
