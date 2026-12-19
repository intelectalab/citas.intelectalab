import type { Metadata } from 'next';
import SiteHeader from './SiteHeader';
import SiteFooter from './SiteFooter';
import SiteExtras from './SiteExtras';
import SiteMotion from './SiteMotion';
import SitePromoBar from './SitePromoBar';
import SiteMobileBar from './SiteMobileBar';
import SiteLater from './SiteLater';
import { siteUrl } from '../web';
import { getSite } from '@/features/web/site';
import { marketStatus } from '@/features/marketplace/public/load';

export async function baseMetadata(): Promise<Metadata> {
  const { site } = await getSite();
  const url = await siteUrl(site);

  return {
    metadataBase: new URL(url),
    title: { default: site.seo_title || site.product_name, template: `%s | ${site.product_name}` },
    description: site.seo_description || site.landing?.description || undefined,
    verification: site.google_verification ? { google: site.google_verification } : undefined,
    openGraph: { siteName: site.product_name, locale: 'es_PE', type: 'website' },
    alternates: { types: { 'application/rss+xml': '/blog/rss.xml' } },
  };
}

export default async function SiteShell({ children }: { children: React.ReactNode }) {
  const [{ site, business_types, plans, rubro_groups }, market] = await Promise.all([getSite(), marketStatus()]);
  const content = site.content;
  const chat = Boolean(site.chat?.enabled);
  const popup = content?.popup && site.contact_form ? content.popup : null;

  return (
    <div className="min-h-screen bg-slate-100/70 text-slate-800 font-sans flex flex-col overflow-x-hidden" data-site>
      {content?.promo && <SitePromoBar promo={content.promo} allowSignup={site.allow_signup} />}
      <SiteHeader site={site} market={market.search_open} />
      <main className="flex-1">{children}</main>
      <SiteFooter site={site} businessTypes={business_types} groups={rubro_groups ?? []} />
      <SiteMobileBar allowSignup={site.allow_signup} whatsapp={site.whatsapp} whatsappMessage={site.whatsapp_message} />
      <SiteExtras site={site} />
      <SiteMotion />
      {(chat || popup) && <SiteLater site={site} plans={chat ? plans : []} businessTypes={chat ? business_types.map(({ slug, name, short_name }) => ({ slug, name, short_name })) : []} popup={popup} />}
    </div>
  );
}
