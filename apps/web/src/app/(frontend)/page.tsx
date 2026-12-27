import type { Metadata } from 'next';
import HomeView from '@/features/web/components/home/HomeView';
import SiteShell, { baseMetadata } from '@/features/web/components/SiteShell';
import { jsonLd, offers, organization, siteUrl } from '@/features/web/web';
import { webGet } from '@/features/web/api';
import { ensureModuleCatalog, type ModuleRow } from '@/lib/modules';
import { getSite } from '@/features/web/site';
import { shareImages } from '@/lib/brand';

export const revalidate = 60;

export async function generateMetadata(): Promise<Metadata> {
  const { site } = await getSite();
  const title = site.seo_title || `${site.product_name}: agenda, clientes y caja para tu negocio`;
  const description = site.seo_description || site.landing?.description || 'Agenda en línea, recordatorios, fichas, caja y reportes para negocios de servicios. Prueba gratis sin tarjeta.';

  return { ...(await baseMetadata()), title: { absolute: title }, description, alternates: { canonical: site.canonical || '/' }, robots: site.noindex ? { index: false, follow: true } : undefined, openGraph: { title, description, url: '/', images: shareImages(site.product_name) } };
}

export default async function HomePage() {
  await ensureModuleCatalog(() => webGet<ModuleRow[]>('/modules'));
  const data = await getSite();
  const { site, plans } = data;
  const landing = site.landing;
  const url = await siteUrl(site);
  const schema = [
    {
      '@context': 'https://schema.org',
      '@type': 'SoftwareApplication',
      name: site.product_name,
      applicationCategory: 'BusinessApplication',
      operatingSystem: 'Web',
      url,
      description: site.seo_description || landing?.description,
      offers: offers(plans, url),
    },
    { '@context': 'https://schema.org', ...organization(site, url) },
    {
      '@context': 'https://schema.org',
      '@type': 'WebPage',
      '@id': `${url}/#portada`,
      name: site.seo_title || site.product_name,
      url,
      about: { '@id': `${url}/#organizacion` },
      publisher: { '@id': `${url}/#organizacion` },
      speakable: { '@type': 'SpeakableSpecification', cssSelector: ['[data-landing-title]', '[data-landing-description]', '[data-faq] summary', '[data-faq] p'] },
    },
    ...(site.faq.length ? [{ '@context': 'https://schema.org', '@type': 'FAQPage', mainEntity: site.faq.map((item) => ({ '@type': 'Question', name: item.q, acceptedAnswer: { '@type': 'Answer', text: item.a } })) }] : []),
  ];

  return (
    <SiteShell>
      <script type="application/ld+json" dangerouslySetInnerHTML={jsonLd(schema)} />
      <HomeView data={data} />
    </SiteShell>
  );
}
