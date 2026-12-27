import { platformConfig } from '@/features/web/api';
import { resolveColors } from '@/lib/brand';

export async function GET() {
  const colors = resolveColors((await platformConfig())?.look.brand);
  return new Response(JSON.stringify({
    id: '/home',
    name: 'CitasPro360',
    short_name: 'CitasPro360',
    description: 'Tu agenda, tus clientes y tus avisos.',
    lang: 'es',
    start_url: '/home',
    scope: '/',
    display: 'standalone',
    theme_color: colors.menu,
    background_color: colors.menu,
    icons: [192, 512].flatMap((size) => ['any', 'maskable'].map((purpose) => ({ src: `/marca/app-${size}.png`, sizes: `${size}x${size}`, type: 'image/png', purpose }))),
  }), { headers: { 'Content-Type': 'application/manifest+json; charset=utf-8', 'Cache-Control': 'public, max-age=300' } });
}
