import { businessApp } from '@/features/microsite/load';
import { businessManifest } from '@/features/microsite/manifest';
import { hostOf, isPlatformHost } from '@/features/web/tenantHost';

export async function GET(request: Request, { params }: { params: Promise<{ slug: string }> }) {
  const app = await businessApp((await params).slug).catch(() => undefined);
  if (app === undefined) return new Response(null, { status: 503, headers: { 'Retry-After': '30' } });
  if (!app) return new Response(null, { status: 404 });
  const own = !isPlatformHost(hostOf(request.headers.get('x-forwarded-host') ?? request.headers.get('host')));

  return new Response(JSON.stringify(businessManifest(app, own)), { headers: { 'Content-Type': 'application/manifest+json; charset=utf-8', 'Cache-Control': 'public, max-age=300' } });
}
