import type { BusinessApp } from './types';

export function businessManifest(app: BusinessApp, ownDomain: boolean) {
  const home = `/reservar/${app.slug}`;
  return {
    id: home,
    name: app.name,
    short_name: app.short_name,
    lang: 'es',
    start_url: ownDomain ? '/' : home,
    scope: ownDomain ? '/' : home,
    display: 'standalone',
    theme_color: app.color,
    background_color: app.background,
    icons: [192, 512].flatMap((size) => ['any', 'maskable'].map((purpose) => ({ src: `/marca/negocio/${app.slug}/${size}.png`, sizes: `${size}x${size}`, type: 'image/png', purpose }))),
  };
}
