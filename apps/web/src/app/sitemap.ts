import type { MetadataRoute } from 'next';
import { webGet } from '@/features/web/api';
import { isMainAddress, siteUrl } from '@/features/web/web';
import { getSite } from '@/features/web/site';
import { marketSitemap } from '@/features/marketplace/public/load';

import type { MicrositioSchemas, SitioSchemas } from '@/types/panel';
export const revalidate = 300;

type Payload = SitioSchemas['SitemapData'];

export default async function sitemap(): Promise<MetadataRoute.Sitemap> {
  const [{ site }, data, market, own] = await Promise.all([getSite(), webGet<Payload>('/web/sitemap'), marketSitemap(), webGet<MicrositioSchemas['SitesSitemap']>('/public/sites/sitemap')]);
  const ownPages = new Set(own?.own_pages ?? []);
  const posts = data?.posts ?? [];
  const url = await siteUrl(site);
  const date = (value: string | null | undefined) => (value ? new Date(value) : undefined);

  return [
    ...(site.noindex || !isMainAddress(site, url) ? [] : [{ url, changeFrequency: 'weekly' as const, priority: 1 }]),
    { url: `${url}/precios`, lastModified: date(data?.plans_updated_at), changeFrequency: 'weekly', priority: 0.9 },
    { url: `${url}/demostracion`, changeFrequency: 'monthly', priority: 0.8 },
    { url: `${url}/rubros`, changeFrequency: 'monthly', priority: 0.8 },
    ...(data?.business_types ?? []).map((type) => ({ url: `${url}/rubros/${type.slug}`, lastModified: date(type.updated_at), changeFrequency: 'monthly' as const, priority: 0.8 })),
    { url: `${url}/blog`, changeFrequency: 'weekly', priority: 0.6 },
    ...posts.map((post) => ({ url: `${url}/blog/${post.slug}`, lastModified: date(post.updated_at), changeFrequency: 'monthly' as const, priority: 0.6 })),
    ...['terminos', 'reserva', 'privacidad', 'cookies'].map((page) => ({ url: `${url}/legal/${page}`, lastModified: date(data?.legal_updated_at), changeFrequency: 'yearly' as const, priority: 0.2 })),
    { url: `${url}/reclamaciones`, changeFrequency: 'yearly', priority: 0.2 },
    { url: `${url}/register`, changeFrequency: 'monthly', priority: 0.7 },
    ...(own?.businesses ?? []).map((business) => ({ url: `${url}/reservar/${business.slug}`, lastModified: date(business.updated_at), changeFrequency: 'weekly' as const, priority: 0.7 })),
    ...(market?.listings ?? []).filter((listing) => !ownPages.has(listing.slug)).map((listing) => ({ url: `${url}/negocio/${listing.slug}`, lastModified: date(listing.updated_at), changeFrequency: 'weekly' as const, priority: 0.7 })),
    ...(market?.search_open ? [
      { url: `${url}/buscar`, changeFrequency: 'daily' as const, priority: 0.8 },
      ...market.pages.map((page) => ({ url: `${url}/buscar/${page.type}/${page.district}`, changeFrequency: 'weekly' as const, priority: 0.6 })),
    ] : []),
  ];
}
