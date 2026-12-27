import { ImageResponse } from 'next/og';
import { onColor } from '@/lib/brand';
import { API_URL } from '@/features/web/web';
import { businessApp } from './load';

const CACHE = { 'Cache-Control': 'public, max-age=300' };

async function picture(slug: string): Promise<string | null> {
  try {
    const res = await fetch(`${process.env.API_INTERNAL_URL || API_URL}/public/booking/${slug}/app-icon`, { cache: 'no-store', signal: AbortSignal.timeout(8000) });
    const type = res.headers.get('content-type')?.split(';')[0] ?? '';
    if (!res.ok || !['image/png', 'image/jpeg'].includes(type)) return null;
    return `data:${type};base64,${Buffer.from(await res.arrayBuffer()).toString('base64')}`;
  } catch {
    return null;
  }
}

export async function appIcon(slug: string, size: number): Promise<Response> {
  const app = await businessApp(slug).catch(() => undefined);
  if (app === undefined) return new Response(null, { status: 503, headers: { 'Retry-After': '30' } });
  if (!app) return new Response(null, { status: 404 });
  const image = app.icon ? await picture(slug) : null;
  const full = app.own_icon ? size : Math.round(size * 0.7);

  return new ImageResponse(
    (
      <div style={{ width: '100%', height: '100%', display: 'flex', alignItems: 'center', justifyContent: 'center', background: image ? 'white' : app.color, color: onColor(app.color), fontSize: Math.round(size * (app.initials.length > 2 ? 0.3 : 0.4)), fontWeight: 700 }}>
        {image ? <img src={image} width={full} height={full} style={{ objectFit: 'contain' }} alt="" /> : app.initials}
      </div>
    ),
    { width: size, height: size, headers: CACHE },
  );
}
