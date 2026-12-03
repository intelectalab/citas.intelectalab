import type { MetadataRoute } from 'next';
import { siteUrl } from '@/features/web/web';
import { getSite } from '@/features/web/site';
import { cmsRobots } from '@/cms/read';

export default async function robots(): Promise<MetadataRoute.Robots> {
  const [{ site }, settings] = await Promise.all([getSite(), cmsRobots()]);
  const url = await siteUrl(site);

  if (settings?.blockAll) return { rules: { userAgent: '*', disallow: '/' } };

  return {
    rules: {
      userAgent: '*',
      allow: ['/', '/rubros', '/precios', '/blog', '/legal', '/reclamaciones', '/register', '/reservar', '/cms-api/media/file'],
      disallow: ['/admin', '/home', '/agenda', '/portal', '/pay', '/plan-pago', '/cita', '/print', '/kiosko', '/promociones', '/login', '/recuperar', '/restablecer', '/settings', '/companies', '/cms', '/cms-api', ...(settings?.disallow ?? [])],
    },
    sitemap: `${url}/sitemap.xml`,
    host: url,
  };
}
