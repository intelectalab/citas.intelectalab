import type { MetadataRoute } from 'next';
import { connection } from 'next/server';
import { hiddenFromSearch } from '@/lib/searchEngines';
import { siteUrl } from '@/features/web/web';
import { getSite } from '@/features/web/site';

export default async function robots(): Promise<MetadataRoute.Robots> {
  await connection();
  if (hiddenFromSearch()) return { rules: { userAgent: '*', disallow: '/' } };

  const { site } = await getSite();
  const url = await siteUrl(site);

  return {
    rules: {
      userAgent: '*',
      allow: ['/', '/rubros', '/precios', '/demostracion', '/blog', '/legal', '/reclamaciones', '/register', '/reservar'],
      disallow: ['/admin', '/home', '/agenda', '/portal', '/pay', '/plan-pago', '/cita', '/regalo', '/print', '/kiosko', '/promociones', '/login', '/recuperar', '/restablecer', '/settings', '/companies', '/medicion', '/vista-previa'],
    },
    sitemap: `${url}/sitemap.xml`,
    host: url,
  };
}
